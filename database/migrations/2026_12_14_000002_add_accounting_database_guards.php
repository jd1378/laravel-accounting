<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The database enforces the ledger's rules again, so a raw query, a queue
 * worker on an old release, or a 2am "quick fix" script is refused too.
 * PostgreSQL only; on other drivers the application guards still apply.
 *
 * Escape hatch: `SELECT set_config('accounting.purge', 'on', true)` inside a
 * transaction allows DELETE (never UPDATE), for erasing a whole ledger.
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
ALTER TABLE accounting_accounts
  ADD CONSTRAINT accounting_accounts_type_check
  CHECK (type IN ('asset', 'liability', 'equity', 'revenue', 'expense'));

ALTER TABLE accounting_periods
  ADD CONSTRAINT accounting_periods_status_check CHECK (status IN ('open', 'closed')),
  ADD CONSTRAINT accounting_periods_range_check CHECK (ends_on > starts_on),
  ADD CONSTRAINT accounting_periods_closed_check CHECK (
    (status = 'open' AND closed_at IS NULL AND checksum IS NULL)
    OR (status = 'closed' AND closed_at IS NOT NULL AND checksum IS NOT NULL AND entry_count IS NOT NULL)
  );

ALTER TABLE accounting_entries
  ADD CONSTRAINT accounting_entries_line_count_check CHECK (line_count >= 2),
  ADD CONSTRAINT accounting_entries_not_self_reversal CHECK (reverses_entry_id IS DISTINCT FROM id);

ALTER TABLE accounting_lines
  ADD CONSTRAINT accounting_lines_amount_check CHECK (amount <> 0);

-- ---- Append-only ---------------------------------------------------------
CREATE OR REPLACE FUNCTION accounting_refuse_change() RETURNS trigger AS $$
BEGIN
  IF TG_OP = 'DELETE' AND coalesce(current_setting('accounting.purge', true), '') = 'on' THEN
    RETURN OLD;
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
  SELECT starts_on INTO l FROM accounting_ledgers WHERE id = NEW.ledger_id FOR SHARE;
  IF l.starts_on IS NOT NULL AND NEW.entry_date < l.starts_on THEN
    RAISE EXCEPTION 'accounting: entry date % is before the books start (%)', NEW.entry_date, l.starts_on;
  END IF;

  SELECT ledger_id, starts_on, ends_on INTO p FROM accounting_periods WHERE id = NEW.period_id;
  IF p.ledger_id IS DISTINCT FROM NEW.ledger_id THEN
    RAISE EXCEPTION 'accounting: period % does not belong to ledger %', NEW.period_id, NEW.ledger_id;
  END IF;
  IF NEW.entry_date < p.starts_on OR NEW.entry_date >= p.ends_on THEN
    RAISE EXCEPTION 'accounting: entry date % is outside its period [%, %)', NEW.entry_date, p.starts_on, p.ends_on;
  END IF;
  -- Covers both "its own period is closed" and "a later period is closed":
  -- nothing is ever written behind the last close.
  IF EXISTS (
    SELECT 1 FROM accounting_periods
    WHERE ledger_id = NEW.ledger_id AND status = 'closed' AND ends_on > NEW.entry_date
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
  SELECT ledger_id, entry_date, line_count INTO e FROM accounting_entries WHERE id = NEW.entry_id;
  IF e.ledger_id IS DISTINCT FROM NEW.ledger_id OR e.entry_date IS DISTINCT FROM NEW.entry_date THEN
    RAISE EXCEPTION 'accounting: line ledger/date must equal its entry''s';
  END IF;
  -- An entry's lines are written once, with it. Rows of the same statement
  -- processed earlier are visible here, so a bulk insert counts correctly.
  SELECT count(*) INTO n FROM accounting_lines WHERE entry_id = NEW.entry_id;
  IF n >= e.line_count THEN
    RAISE EXCEPTION 'accounting: entry % already has its % lines', NEW.entry_id, e.line_count;
  END IF;

  SELECT ledger_id, is_postable, requires_party INTO a FROM accounting_accounts WHERE id = NEW.account_id;
  IF a.ledger_id IS DISTINCT FROM NEW.ledger_id THEN
    RAISE EXCEPTION 'accounting: account % belongs to another ledger', NEW.account_id;
  END IF;
  IF NOT a.is_postable THEN
    RAISE EXCEPTION 'accounting: account % is a group account and cannot be posted to', NEW.account_id;
  END IF;
  IF a.requires_party AND NEW.party_id IS NULL THEN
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
  SELECT count(*), coalesce(sum(amount), 0) INTO n, s FROM accounting_lines WHERE entry_id = NEW.id;
  IF n <> NEW.line_count OR s <> 0 THEN
    RAISE EXCEPTION 'accounting: entry % is not balanced (% of % lines, sum %)', NEW.id, n, NEW.line_count, s;
  END IF;
  RETURN NULL;
END
$$ LANGUAGE plpgsql;

CREATE CONSTRAINT TRIGGER accounting_entries_balanced AFTER INSERT ON accounting_entries
  DEFERRABLE INITIALLY DEFERRED
  FOR EACH ROW EXECUTE FUNCTION accounting_entry_balanced();

-- ---- Accounts ------------------------------------------------------------
CREATE OR REPLACE FUNCTION accounting_accounts_guard() RETURNS trigger AS $$
BEGIN
  IF NEW.ledger_id <> OLD.ledger_id OR NEW.code <> OLD.code OR NEW.type <> OLD.type THEN
    RAISE EXCEPTION 'accounting: an account''s ledger, code and type never change; open a new account';
  END IF;
  IF (NEW.is_postable IS DISTINCT FROM OLD.is_postable OR NEW.requires_party IS DISTINCT FROM OLD.requires_party)
     AND EXISTS (SELECT 1 FROM accounting_lines WHERE account_id = OLD.id) THEN
    RAISE EXCEPTION 'accounting: account % has lines; its posting rules are fixed', OLD.id;
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_accounts_guard BEFORE UPDATE ON accounting_accounts
  FOR EACH ROW EXECUTE FUNCTION accounting_accounts_guard();

-- ---- Periods -------------------------------------------------------------
-- open -> closed is the only transition; a closed period is final.
CREATE OR REPLACE FUNCTION accounting_periods_guard() RETURNS trigger AS $$
BEGIN
  IF TG_OP = 'DELETE' THEN
    IF coalesce(current_setting('accounting.purge', true), '') = 'on' OR OLD.status = 'open' THEN
      RETURN OLD;
    END IF;
    RAISE EXCEPTION 'accounting: closed period % is permanent', OLD.key;
  END IF;
  IF OLD.status = 'closed' THEN
    RAISE EXCEPTION 'accounting: period % is closed and final; corrections post into an open period', OLD.key;
  END IF;
  IF NEW.ledger_id <> OLD.ledger_id OR NEW.key <> OLD.key OR NEW.fiscal_year <> OLD.fiscal_year
     OR NEW.starts_on <> OLD.starts_on OR NEW.ends_on <> OLD.ends_on THEN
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
