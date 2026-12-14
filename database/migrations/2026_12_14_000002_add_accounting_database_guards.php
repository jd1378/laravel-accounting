<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The database enforces the ledger's rules again, so a raw query, a queue
 * worker on an old release, or a 2am "quick fix" script is refused too.
 * PostgreSQL only; on other drivers the application guards still apply.
 *
 * Escape hatch, for erasing one whole ledger: inside a transaction,
 * `SELECT set_config('accounting.purge_ledger', '<ledger id>', true)` allows
 * DELETE (never UPDATE) of that ledger's rows, and refuses any INSERT into it
 * for the rest of the transaction, so it cannot be used to rewrite history.
 * Any SQL session can set it: the real control is that only the application
 * role can write these tables (see ARCHITECTURE.md, "Database roles").
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('accounting.connection');
    }

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        if ($db->getDriverName() !== 'pgsql') {
            return;
        }

        $db->unprepared(<<<'SQL'
ALTER TABLE accounting_currencies
  ADD CONSTRAINT accounting_currencies_scale_check CHECK (scale BETWEEN 0 AND 8),
  ADD CONSTRAINT accounting_currencies_code_check CHECK (code ~ '^[A-Z0-9]{2,10}$');

ALTER TABLE accounting_accounts
  ADD CONSTRAINT accounting_accounts_type_check
  CHECK (type IN ('asset', 'liability', 'equity', 'revenue', 'expense'));

ALTER TABLE accounting_periods
  ADD CONSTRAINT accounting_periods_status_check CHECK (status IN ('open', 'soft_closed', 'closed')),
  ADD CONSTRAINT accounting_periods_range_check CHECK (ends_before > starts_on),
  ADD CONSTRAINT accounting_periods_closed_check CHECK (
    (status IN ('open', 'soft_closed') AND closed_at IS NULL AND checksum IS NULL)
    OR (status = 'closed' AND closed_at IS NOT NULL AND checksum IS NOT NULL AND entry_count IS NOT NULL)
  );

ALTER TABLE accounting_entries
  ADD CONSTRAINT accounting_entries_line_count_check CHECK (line_count >= 2),
  ADD CONSTRAINT accounting_entries_not_self_reversal CHECK (reverses_entry_id IS DISTINCT FROM id);

ALTER TABLE accounting_lines
  -- A revaluation line moves base value without moving units (amount 0); a
  -- tiny foreign amount can be worth 0 in base. Never both zero.
  ADD CONSTRAINT accounting_lines_amount_check CHECK (amount <> 0 OR base_amount <> 0);

-- ---- Append-only ---------------------------------------------------------
CREATE OR REPLACE FUNCTION accounting_purging(ledger text) RETURNS boolean AS $$
  SELECT coalesce(current_setting('accounting.purge_ledger', true), '') = ledger;
$$ LANGUAGE sql STABLE;

CREATE OR REPLACE FUNCTION accounting_refuse_change() RETURNS trigger AS $$
BEGIN
  IF TG_OP = 'DELETE' THEN
    IF TG_TABLE_NAME = 'accounting_period_balances' THEN
      IF accounting_purging((SELECT ledger_id FROM accounting_periods WHERE id = OLD.period_id)) THEN
        RETURN OLD;
      END IF;
    ELSIF accounting_purging(OLD.ledger_id) THEN
      RETURN OLD;
    END IF;
  END IF;
  RAISE EXCEPTION 'accounting: % is append-only; post a reversing entry instead', TG_TABLE_NAME;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_entries_append_only BEFORE UPDATE OR DELETE ON accounting_entries
  FOR EACH ROW EXECUTE FUNCTION accounting_refuse_change();
CREATE TRIGGER accounting_lines_append_only BEFORE UPDATE OR DELETE ON accounting_lines
  FOR EACH ROW EXECUTE FUNCTION accounting_refuse_change();
CREATE TRIGGER accounting_period_balances_append_only BEFORE UPDATE OR DELETE ON accounting_period_balances
  FOR EACH ROW EXECUTE FUNCTION accounting_refuse_change();

-- ---- Entry insert --------------------------------------------------------
-- The ledger row is locked FOR SHARE: every posting shares it, a period close
-- takes it FOR UPDATE. Without this, under READ COMMITTED a backdated entry
-- can read "open", a close can commit, and then the entry commits into a
-- closed period; the check below cannot see an uncommitted close.
CREATE OR REPLACE FUNCTION accounting_entries_insert_guard() RETURNS trigger AS $$
DECLARE
  l record;
  p record;
  r record;
BEGIN
  IF accounting_purging(NEW.ledger_id) THEN
    RAISE EXCEPTION 'accounting: ledger % is being purged', NEW.ledger_id;
  END IF;
  SELECT starts_on INTO l FROM accounting_ledgers WHERE id = NEW.ledger_id FOR SHARE;
  IF l.starts_on IS NOT NULL AND NEW.entry_date < l.starts_on THEN
    RAISE EXCEPTION 'accounting: entry date % is before the books start (%)', NEW.entry_date, l.starts_on;
  END IF;

  SELECT ledger_id, starts_on, ends_before INTO p FROM accounting_periods WHERE id = NEW.period_id;
  IF p.ledger_id IS DISTINCT FROM NEW.ledger_id THEN
    RAISE EXCEPTION 'accounting: period % does not belong to ledger %', NEW.period_id, NEW.ledger_id;
  END IF;
  IF NEW.entry_date < p.starts_on OR NEW.entry_date >= p.ends_before THEN
    RAISE EXCEPTION 'accounting: entry date % is outside its period [%, %)', NEW.entry_date, p.starts_on, p.ends_before;
  END IF;
  -- Covers both "its own period is closed" and "a later period is closed":
  -- nothing is ever written behind the last close. Behind a soft close only
  -- adjustments may be written.
  IF EXISTS (
    SELECT 1 FROM accounting_periods
    WHERE ledger_id = NEW.ledger_id AND ends_before > NEW.entry_date
      AND (status = 'closed' OR (status = 'soft_closed' AND NOT NEW.is_adjustment))
  ) THEN
    RAISE EXCEPTION 'accounting: % is inside a closed period; post the correction in an open period', NEW.entry_date;
  END IF;

  IF NEW.reverses_entry_id IS NOT NULL THEN
    SELECT ledger_id, reverses_entry_id INTO r FROM accounting_entries WHERE id = NEW.reverses_entry_id;
    IF r.ledger_id IS DISTINCT FROM NEW.ledger_id THEN
      RAISE EXCEPTION 'accounting: an entry can only reverse an entry of its own ledger';
    END IF;
    IF r.reverses_entry_id IS NOT NULL THEN
      RAISE EXCEPTION 'accounting: a reversal cannot itself be reversed; post the correct entry instead';
    END IF;
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_entries_insert_guard BEFORE INSERT ON accounting_entries
  FOR EACH ROW EXECUTE FUNCTION accounting_entries_insert_guard();

-- ---- Line insert ---------------------------------------------------------
CREATE OR REPLACE FUNCTION accounting_lines_insert_guard() RETURNS trigger AS $$
DECLARE
  e record;
  a record;
  n integer;
BEGIN
  IF accounting_purging(NEW.ledger_id) THEN
    RAISE EXCEPTION 'accounting: ledger % is being purged', NEW.ledger_id;
  END IF;
  SELECT ledger_id, entry_date, line_count INTO e FROM accounting_entries WHERE id = NEW.entry_id;
  IF e.ledger_id IS DISTINCT FROM NEW.ledger_id OR e.entry_date IS DISTINCT FROM NEW.entry_date THEN
    RAISE EXCEPTION 'accounting: line ledger/date must equal its entry''s';
  END IF;
  IF NEW.currency = (SELECT base_currency FROM accounting_ledgers WHERE id = NEW.ledger_id)
     AND NEW.amount <> NEW.base_amount THEN
    RAISE EXCEPTION 'accounting: a base-currency line must have amount = base_amount';
  END IF;
  -- An entry's lines are written once, with it. Rows of the same statement
  -- processed earlier are visible here, so a bulk insert counts correctly.
  SELECT count(*) INTO n FROM accounting_lines WHERE entry_id = NEW.entry_id;
  IF n >= e.line_count THEN
    RAISE EXCEPTION 'accounting: entry % already has its % lines', NEW.entry_id, e.line_count;
  END IF;
  IF EXISTS (
    SELECT 1 FROM accounting_periods
    WHERE ledger_id = NEW.ledger_id AND status = 'closed' AND ends_before > NEW.entry_date
  ) THEN
    RAISE EXCEPTION 'accounting: % is inside a closed period', NEW.entry_date;
  END IF;

  SELECT ledger_id, is_postable, requires_party, fixed_currency INTO a FROM accounting_accounts WHERE id = NEW.account_id;
  IF a.fixed_currency IS NOT NULL AND a.fixed_currency <> NEW.currency THEN
    RAISE EXCEPTION 'accounting: account % only takes % lines', NEW.account_id, a.fixed_currency;
  END IF;
  IF a.ledger_id IS DISTINCT FROM NEW.ledger_id THEN
    RAISE EXCEPTION 'accounting: account % belongs to another ledger', NEW.account_id;
  END IF;
  IF NOT a.is_postable THEN
    RAISE EXCEPTION 'accounting: account % is a group account and cannot be posted to', NEW.account_id;
  END IF;
  IF a.requires_party AND (NEW.party_id IS NULL OR NEW.party_type IS NULL) THEN
    RAISE EXCEPTION 'accounting: account % is a control account; the line needs a party', NEW.account_id;
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_lines_insert_guard BEFORE INSERT ON accounting_lines
  FOR EACH ROW EXECUTE FUNCTION accounting_lines_insert_guard();

-- ---- Balanced at commit --------------------------------------------------
-- Deferred: the header is inserted before its lines, so the check can only
-- run once the transaction is done writing.
CREATE OR REPLACE FUNCTION accounting_entry_balanced() RETURNS trigger AS $$
DECLARE
  n integer;
  s numeric;
BEGIN
  SELECT count(*), coalesce(sum(base_amount), 0) INTO n, s FROM accounting_lines WHERE entry_id = NEW.id;
  IF n <> NEW.line_count OR s <> 0 THEN
    RAISE EXCEPTION 'accounting: entry % is not balanced (% of % lines, sum %)', NEW.id, n, NEW.line_count, s;
  END IF;
  IF EXISTS (
    SELECT 1 FROM accounting_lines WHERE entry_id = NEW.id GROUP BY currency HAVING sum(amount) <> 0
  ) THEN
    RAISE EXCEPTION 'accounting: entry % does not balance in every currency', NEW.id;
  END IF;
  RETURN NULL;
END
$$ LANGUAGE plpgsql;

CREATE CONSTRAINT TRIGGER accounting_entries_balanced AFTER INSERT ON accounting_entries
  DEFERRABLE INITIALLY DEFERRED
  FOR EACH ROW EXECUTE FUNCTION accounting_entry_balanced();

-- ---- Accounts ------------------------------------------------------------
CREATE OR REPLACE FUNCTION accounting_accounts_guard() RETURNS trigger AS $$
DECLARE
  p record;
BEGIN
  IF TG_OP = 'UPDATE' THEN
    IF NEW.ledger_id <> OLD.ledger_id OR NEW.code <> OLD.code OR NEW.type <> OLD.type THEN
      RAISE EXCEPTION 'accounting: an account''s ledger, code and type never change; open a new account';
    END IF;
    IF (NEW.is_postable IS DISTINCT FROM OLD.is_postable OR NEW.requires_party IS DISTINCT FROM OLD.requires_party
        OR NEW.fixed_currency IS DISTINCT FROM OLD.fixed_currency)
       AND EXISTS (SELECT 1 FROM accounting_lines WHERE account_id = OLD.id) THEN
      RAISE EXCEPTION 'accounting: account % has lines; its posting rules are fixed', OLD.id;
    END IF;
  END IF;

  IF NEW.parent_id IS NOT NULL AND (TG_OP = 'INSERT' OR NEW.parent_id IS DISTINCT FROM OLD.parent_id) THEN
    SELECT ledger_id, type, is_postable INTO p FROM accounting_accounts WHERE id = NEW.parent_id;
    IF p.ledger_id IS DISTINCT FROM NEW.ledger_id OR p.type IS DISTINCT FROM NEW.type OR p.is_postable THEN
      RAISE EXCEPTION 'accounting: a parent must be a group account of the same ledger and type';
    END IF;
    IF EXISTS (
      WITH RECURSIVE up(id, parent_id) AS (
        SELECT id, parent_id FROM accounting_accounts WHERE id = NEW.parent_id
        UNION
        SELECT a.id, a.parent_id FROM accounting_accounts a JOIN up ON a.id = up.parent_id
      )
      SELECT 1 FROM up WHERE id = NEW.id
    ) THEN
      RAISE EXCEPTION 'accounting: account parents may not form a cycle';
    END IF;
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_accounts_guard BEFORE INSERT OR UPDATE ON accounting_accounts
  FOR EACH ROW EXECUTE FUNCTION accounting_accounts_guard();

-- ---- Ledgers -------------------------------------------------------------
CREATE OR REPLACE FUNCTION accounting_ledgers_guard() RETURNS trigger AS $$
BEGIN
  IF (NEW.base_currency, NEW.timezone, NEW.starts_on)
       IS DISTINCT FROM (OLD.base_currency, OLD.timezone, OLD.starts_on)
     AND EXISTS (SELECT 1 FROM accounting_entries WHERE ledger_id = OLD.id) THEN
    RAISE EXCEPTION 'accounting: a ledger with entries keeps its base currency, timezone and start date';
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_ledgers_guard BEFORE UPDATE ON accounting_ledgers
  FOR EACH ROW EXECUTE FUNCTION accounting_ledgers_guard();

-- ---- Currencies ----------------------------------------------------------
CREATE OR REPLACE FUNCTION accounting_currencies_guard() RETURNS trigger AS $$
BEGIN
  IF NEW.code <> OLD.code OR NEW.scale <> OLD.scale THEN
    RAISE EXCEPTION 'accounting: a currency''s code and scale never change';
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_currencies_guard BEFORE UPDATE ON accounting_currencies
  FOR EACH ROW EXECUTE FUNCTION accounting_currencies_guard();

-- ---- Periods -------------------------------------------------------------
-- open -> closed is the only transition; a closed period is final.
CREATE OR REPLACE FUNCTION accounting_periods_guard() RETURNS trigger AS $$
BEGIN
  IF TG_OP = 'DELETE' THEN
    IF accounting_purging(OLD.ledger_id) OR OLD.status = 'open' THEN
      RETURN OLD;
    END IF;
    RAISE EXCEPTION 'accounting: closed period % is permanent', OLD.key;
  END IF;
  IF OLD.status = 'closed' THEN
    RAISE EXCEPTION 'accounting: period % is closed and final; corrections post into an open period', OLD.key;
  END IF;
  -- open <-> soft_closed, and either -> closed. A soft-closed period
  -- reopens only while no later period is closed.
  IF NEW.status = 'open' AND OLD.status = 'soft_closed' AND EXISTS (
    SELECT 1 FROM accounting_periods
    WHERE ledger_id = OLD.ledger_id AND status = 'closed' AND starts_on > OLD.starts_on
  ) THEN
    RAISE EXCEPTION 'accounting: period % cannot reopen behind a closed period', OLD.key;
  END IF;
  IF NEW.ledger_id <> OLD.ledger_id OR NEW.key <> OLD.key OR NEW.fiscal_year <> OLD.fiscal_year
     OR NEW.starts_on <> OLD.starts_on OR NEW.ends_before <> OLD.ends_before THEN
    RAISE EXCEPTION 'accounting: a period''s identity and bounds never change';
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_periods_guard BEFORE UPDATE OR DELETE ON accounting_periods
  FOR EACH ROW EXECUTE FUNCTION accounting_periods_guard();
SQL);
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());
        if ($db->getDriverName() !== 'pgsql') {
            return;
        }

        $db->unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS accounting_currencies_guard ON accounting_currencies;
DROP TRIGGER IF EXISTS accounting_ledgers_guard ON accounting_ledgers;
DROP TRIGGER IF EXISTS accounting_periods_guard ON accounting_periods;
DROP TRIGGER IF EXISTS accounting_accounts_guard ON accounting_accounts;
DROP TRIGGER IF EXISTS accounting_entries_balanced ON accounting_entries;
DROP TRIGGER IF EXISTS accounting_lines_insert_guard ON accounting_lines;
DROP TRIGGER IF EXISTS accounting_entries_insert_guard ON accounting_entries;
DROP TRIGGER IF EXISTS accounting_period_balances_append_only ON accounting_period_balances;
DROP TRIGGER IF EXISTS accounting_lines_append_only ON accounting_lines;
DROP TRIGGER IF EXISTS accounting_entries_append_only ON accounting_entries;
DROP FUNCTION IF EXISTS accounting_periods_guard();
DROP FUNCTION IF EXISTS accounting_accounts_guard();
DROP FUNCTION IF EXISTS accounting_entry_balanced();
DROP FUNCTION IF EXISTS accounting_lines_insert_guard();
DROP FUNCTION IF EXISTS accounting_entries_insert_guard();
DROP FUNCTION IF EXISTS accounting_refuse_change();
DROP FUNCTION IF EXISTS accounting_purging(text);
DROP FUNCTION IF EXISTS accounting_ledgers_guard();
DROP FUNCTION IF EXISTS accounting_currencies_guard();
ALTER TABLE accounting_lines DROP CONSTRAINT IF EXISTS accounting_lines_amount_check;
ALTER TABLE accounting_entries DROP CONSTRAINT IF EXISTS accounting_entries_not_self_reversal;
ALTER TABLE accounting_entries DROP CONSTRAINT IF EXISTS accounting_entries_line_count_check;
ALTER TABLE accounting_periods DROP CONSTRAINT IF EXISTS accounting_periods_closed_check;
ALTER TABLE accounting_periods DROP CONSTRAINT IF EXISTS accounting_periods_range_check;
ALTER TABLE accounting_periods DROP CONSTRAINT IF EXISTS accounting_periods_status_check;
ALTER TABLE accounting_accounts DROP CONSTRAINT IF EXISTS accounting_accounts_type_check;
SQL);
    }
};
