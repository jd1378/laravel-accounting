<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Balance does not depend on anything here: every transfer row is balanced by
 * the CHECKs of the first migration. These PostgreSQL triggers enforce the
 * rules a CHECK or a foreign key cannot express, so a raw query, an old
 * release or a 2am script is refused too: append-only (TRUNCATE included),
 * forward-only counters, the period lifecycle and its certificate, account
 * rules, the posting/close lock, and "no transfer added to an entry later".
 * Close policy (a period has ended, earlier ones are closed: both
 * configurable) and the certificate checksum stay in the application and
 * the invariant checker. They assume READ COMMITTED, as the
 * package does: a close, a new period, or a change of an account's posting
 * rules or a ledger's base currency, timezone or start date under another
 * isolation level is refused, and a posting whose snapshot predates a close
 * fails to serialize.
 * On other drivers the application guards and the invariant checker still
 * apply.
 *
 * Escape hatch, for erasing one whole ledger: inside a transaction,
 * `SELECT set_config('accounting.purge_ledger', '<ledger id>', true)` allows
 * DELETE (never UPDATE) of that ledger's rows. The guarantee is checked at
 * commit: every entry, transfer, account, counter and period with a close
 * history deleted that way must have taken its ledger with it, and a closed
 * period that stays must still hold a certificate equal to what its entries
 * sum to (whatever the flag says by then): the flag erases a whole ledger,
 * never single rows. Inserts of that ledger's rows are refused while the flag
 * is set, which only makes a misuse fail earlier. Any SQL session can set it:
 * the real control is that only the application role can write these tables.
 *
 * The functions run with search_path = pg_catalog, <schema>, pg_temp, so a
 * table or function of another schema, or a temporary one, cannot stand in
 * for the real one. The helpers are called with arguments cast to their
 * exact parameter types, so an overload in <schema> taking the column types
 * cannot win either. That still leaves operators and built-ins called with
 * inexact types: no role but the owner may hold CREATE on <schema>.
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
  ADD CONSTRAINT accounting_currencies_decimals_check CHECK (decimals BETWEEN 0 AND 8),
  ADD CONSTRAINT accounting_currencies_code_check CHECK (code ~ '^[A-Z0-9]{2,10}$');

ALTER TABLE accounting_accounts
  ADD CONSTRAINT accounting_accounts_type_check
  CHECK (type IN ('asset', 'liability', 'equity', 'revenue', 'expense'));

ALTER TABLE accounting_sequences
  ADD CONSTRAINT accounting_sequences_next_value_check CHECK (next_value >= 1);
ALTER TABLE accounting_balance_locks
  ADD CONSTRAINT accounting_balance_locks_version_check CHECK (version >= 0);
ALTER TABLE accounting_period_balances
  ADD CONSTRAINT accounting_period_balances_base_check CHECK (base_debit >= 0 AND base_credit >= 0);

ALTER TABLE accounting_periods
  ADD CONSTRAINT accounting_periods_entry_count_check CHECK (entry_count >= 0),
  ADD CONSTRAINT accounting_periods_status_check CHECK (status IN ('open', 'soft_closed', 'closed')),
  ADD CONSTRAINT accounting_periods_range_check CHECK (ends_before > starts_on),
  ADD CONSTRAINT accounting_periods_closed_check CHECK (
    (status IN ('open', 'soft_closed') AND closed_at IS NULL AND checksum IS NULL)
    OR (status = 'closed' AND closed_at IS NOT NULL AND checksum IS NOT NULL AND entry_count IS NOT NULL)
  );

CREATE OR REPLACE FUNCTION accounting_purging(ledger text) RETURNS boolean AS $$
  SELECT coalesce(current_setting('accounting.purge_ledger', true), '') = ledger;
$$ LANGUAGE sql STABLE;

-- ---- Append-only ---------------------------------------------------------
CREATE OR REPLACE FUNCTION accounting_refuse_change() RETURNS trigger AS $$
DECLARE
  p record;
BEGIN
  IF TG_OP = 'DELETE' THEN
    IF TG_TABLE_NAME = 'accounting_period_balances' THEN
      -- FOR SHARE: a close in flight (which updates the period row) waits
      -- for this delete, or this waits for the close and sees it.
      SELECT ledger_id, status INTO p FROM accounting_periods WHERE id = OLD.period_id FOR SHARE;
      -- Until its period closes, a row is no certificate yet: a stray one
      -- must be removable, or the period could never close.
      IF accounting_purging(p.ledger_id::text) OR p.status <> 'closed' THEN
        RETURN OLD;
      END IF;
    ELSIF accounting_purging(OLD.ledger_id::text) THEN
      RETURN OLD;
    END IF;
  END IF;
  RAISE EXCEPTION 'accounting: % is append-only; post a reversing entry instead', TG_TABLE_NAME;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_entries_append_only BEFORE UPDATE OR DELETE ON accounting_entries
  FOR EACH ROW EXECUTE FUNCTION accounting_refuse_change();
CREATE TRIGGER accounting_transfers_append_only BEFORE UPDATE OR DELETE ON accounting_transfers
  FOR EACH ROW EXECUTE FUNCTION accounting_refuse_change();
CREATE TRIGGER accounting_period_balances_append_only BEFORE UPDATE OR DELETE ON accounting_period_balances
  FOR EACH ROW EXECUTE FUNCTION accounting_refuse_change();

-- TRUNCATE fires no row trigger. Refused outright (CASCADE from another
-- table included): one ledger is erased with the purge flag and DELETE.
CREATE OR REPLACE FUNCTION accounting_refuse_truncate() RETURNS trigger AS $$
BEGIN
  RAISE EXCEPTION 'accounting: % cannot be truncated; erase a ledger with purgeLedger()', TG_TABLE_NAME;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_entries_no_truncate BEFORE TRUNCATE ON accounting_entries
  FOR EACH STATEMENT EXECUTE FUNCTION accounting_refuse_truncate();
CREATE TRIGGER accounting_transfers_no_truncate BEFORE TRUNCATE ON accounting_transfers
  FOR EACH STATEMENT EXECUTE FUNCTION accounting_refuse_truncate();
CREATE TRIGGER accounting_period_balances_no_truncate BEFORE TRUNCATE ON accounting_period_balances
  FOR EACH STATEMENT EXECUTE FUNCTION accounting_refuse_truncate();
CREATE TRIGGER accounting_periods_no_truncate BEFORE TRUNCATE ON accounting_periods
  FOR EACH STATEMENT EXECUTE FUNCTION accounting_refuse_truncate();
CREATE TRIGGER accounting_sequences_no_truncate BEFORE TRUNCATE ON accounting_sequences
  FOR EACH STATEMENT EXECUTE FUNCTION accounting_refuse_truncate();

-- ---- Counters ------------------------------------------------------------
-- A counter only moves forward: a deleted or rewound one would issue a
-- number again.
CREATE OR REPLACE FUNCTION accounting_sequences_guard() RETURNS trigger AS $$
BEGIN
  IF TG_OP = 'DELETE' THEN
    IF accounting_purging(OLD.ledger_id::text) THEN
      RETURN OLD;
    END IF;
    RAISE EXCEPTION 'accounting: counter %/% cannot be deleted', OLD.series, OLD.scope;
  END IF;
  IF (NEW.ledger_id, NEW.series, NEW.scope) IS DISTINCT FROM (OLD.ledger_id, OLD.series, OLD.scope)
     OR NEW.next_value < OLD.next_value THEN
    RAISE EXCEPTION 'accounting: counter %/% only moves forward', OLD.series, OLD.scope;
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_sequences_guard BEFORE UPDATE OR DELETE ON accounting_sequences
  FOR EACH ROW EXECUTE FUNCTION accounting_sequences_guard();

-- ---- Certificate ---------------------------------------------------------
-- A period's certificate rows are exactly what its entries sum to, per
-- account, currency and party: the stored rows (one per key, the primary
-- key) minus every side of the period's transfers leave nothing, and each
-- key has one stored row and at least one side. One aggregate, since a
-- function's queries run without parallel workers.
CREATE OR REPLACE FUNCTION accounting_certificate_matches(period bpchar) RETURNS boolean AS $$
  SELECT NOT EXISTS (
    SELECT 1 FROM (
      SELECT account_id, currency, party_key, net_amount, base_debit, base_credit, 1 AS stored
        FROM accounting_period_balances WHERE period_id = period
      UNION ALL
      SELECT s.account_id, s.currency,
             CASE WHEN s.party_id IS NULL THEN '' ELSE s.party_type || ':' || s.party_id END,
             -s.amount,
             -CASE WHEN s.base_amount > 0 THEN s.base_amount ELSE 0 END,
             -CASE WHEN s.base_amount < 0 THEN -s.base_amount ELSE 0 END,
             0
        FROM accounting_transfer_sides s JOIN accounting_entries e ON e.id = s.entry_id
       WHERE e.period_id = period
    ) r
    GROUP BY account_id, currency, party_key
    HAVING sum(stored) <> 1 OR count(*) = 1
        OR sum(net_amount) <> 0 OR sum(base_debit) <> 0 OR sum(base_credit) <> 0);
$$ LANGUAGE sql STABLE;

-- ---- Purge erases whole ledgers -------------------------------------------
-- Deferred: a purge deletes the ledger row last. Rows the purge flag let a
-- transaction delete are only gone for good with their whole ledger, so the
-- flag cannot delete one entry of a closed period.
CREATE OR REPLACE FUNCTION accounting_purge_complete() RETURNS trigger AS $$
BEGIN
  IF TG_TABLE_NAME = 'accounting_period_balances' THEN
    -- Not the flag (it may be reset before commit): a closed period still
    -- here must still be fully certified. A close that cleared stray rows of
    -- its period before certifying it passes; a lost certificate row fails.
    IF EXISTS (SELECT 1 FROM accounting_periods WHERE id = OLD.period_id AND status = 'closed')
       AND NOT accounting_certificate_matches(OLD.period_id) THEN
      RAISE EXCEPTION 'accounting: a certificate row of closed period % was deleted; only a whole ledger is purged', OLD.period_id;
    END IF;
  ELSIF EXISTS (SELECT 1 FROM accounting_ledgers WHERE id = OLD.ledger_id) THEN
    RAISE EXCEPTION 'accounting: rows of % were deleted while ledger % stays; only a whole ledger is purged', TG_TABLE_NAME, OLD.ledger_id;
  END IF;
  RETURN NULL;
END
$$ LANGUAGE plpgsql;

CREATE CONSTRAINT TRIGGER accounting_entries_purged AFTER DELETE ON accounting_entries
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION accounting_purge_complete();
CREATE CONSTRAINT TRIGGER accounting_transfers_purged AFTER DELETE ON accounting_transfers
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION accounting_purge_complete();
CREATE CONSTRAINT TRIGGER accounting_accounts_purged AFTER DELETE ON accounting_accounts
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION accounting_purge_complete();
CREATE CONSTRAINT TRIGGER accounting_sequences_purged AFTER DELETE ON accounting_sequences
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION accounting_purge_complete();
CREATE CONSTRAINT TRIGGER accounting_periods_purged AFTER DELETE ON accounting_periods
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
  WHEN (OLD.status <> 'open' OR OLD.soft_closed_at IS NOT NULL OR OLD.reopened_at IS NOT NULL)
  EXECUTE FUNCTION accounting_purge_complete();
CREATE CONSTRAINT TRIGGER accounting_period_balances_purged AFTER DELETE ON accounting_period_balances
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION accounting_purge_complete();

-- ---- Entry insert --------------------------------------------------------
-- The ledger row is locked FOR SHARE: every posting shares it, a close takes
-- it FOR UPDATE, so a close and a backdated posting cannot interleave. A
-- close also writes a new version of the ledger row (see the period guard),
-- so a transaction whose snapshot predates a close of any period fails to
-- serialize here instead of reading that period open.
CREATE OR REPLACE FUNCTION accounting_entries_insert_guard() RETURNS trigger AS $$
DECLARE
  l record;
  p record;
BEGIN
  IF accounting_purging(NEW.ledger_id::text) THEN
    RAISE EXCEPTION 'accounting: ledger % is being purged', NEW.ledger_id;
  END IF;
  SELECT starts_on INTO l FROM accounting_ledgers WHERE id = NEW.ledger_id FOR SHARE;
  IF NEW.entry_date < l.starts_on THEN
    RAISE EXCEPTION 'accounting: entry date % is before the books start (%)', NEW.entry_date, l.starts_on;
  END IF;

  SELECT ledger_id, starts_on, ends_before INTO p FROM accounting_periods WHERE id = NEW.period_id FOR SHARE;
  IF p.ledger_id IS DISTINCT FROM NEW.ledger_id THEN
    RAISE EXCEPTION 'accounting: period % does not belong to ledger %', NEW.period_id, NEW.ledger_id;
  END IF;
  IF NEW.entry_date < p.starts_on OR NEW.entry_date >= p.ends_before THEN
    RAISE EXCEPTION 'accounting: entry date % is outside its period [%, %)', NEW.entry_date, p.starts_on, p.ends_before;
  END IF;
  -- When it was recorded: the database clock (UTC), not a writer's. The
  -- statement's time, after the locks above, not the transaction's start:
  -- the gapless counter is held until commit, so later numbers get later
  -- times, and each entry of a batch gets its own.
  NEW.created_at := clock_timestamp() AT TIME ZONE 'UTC';
  -- Nothing is written behind a hard close; behind a soft close only
  -- adjusting entries.
  IF EXISTS (
    SELECT 1 FROM accounting_periods
    WHERE ledger_id = NEW.ledger_id AND ends_before > NEW.entry_date
      AND (status = 'closed' OR (status = 'soft_closed' AND NOT NEW.is_adjustment))
  ) THEN
    RAISE EXCEPTION 'accounting: % is inside a closed period; post the correction in an open period', NEW.entry_date;
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_entries_insert_guard BEFORE INSERT ON accounting_entries
  FOR EACH ROW EXECUTE FUNCTION accounting_entries_insert_guard();

-- ---- Transfer insert -----------------------------------------------------
-- The keys are bpchar like the columns: a text parameter would compare as
-- id::text = acct, which no index serves (a scan of every ledger's accounts).
CREATE OR REPLACE FUNCTION accounting_transfer_side_ok(acct bpchar, ledger bpchar, cur text, ptype text, pid text) RETURNS void AS $$
DECLARE
  a record;
BEGIN
  -- FOR SHARE: a concurrent change of the account's rules (allowed only
  -- while it has no transfers) waits for this insert, and vice versa.
  SELECT is_postable, parties, fixed_currency INTO a FROM accounting_accounts WHERE id = acct AND ledger_id = ledger FOR SHARE;
  IF NOT a.is_postable THEN
    RAISE EXCEPTION 'accounting: account % is a group account and cannot be posted to', acct;
  END IF;
  IF a.fixed_currency IS NOT NULL AND a.fixed_currency <> cur THEN
    RAISE EXCEPTION 'accounting: account % only takes % rows', acct, a.fixed_currency;
  END IF;
  IF a.parties = 'required' AND pid IS NULL THEN
    RAISE EXCEPTION 'accounting: account % needs a party', acct;
  END IF;
  IF a.parties = 'none' AND pid IS NOT NULL THEN
    RAISE EXCEPTION 'accounting: account % takes no party', acct;
  END IF;
END
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION accounting_transfers_insert_guard() RETURNS trigger AS $$
DECLARE
  e record;
BEGIN
  IF accounting_purging(NEW.ledger_id::text) THEN
    RAISE EXCEPTION 'accounting: ledger % is being purged', NEW.ledger_id;
  END IF;
  SELECT transfer_count INTO e FROM accounting_entries WHERE id = NEW.entry_id;
  -- seq is unique per entry, so seq in 1..transfer_count caps the rows at
  -- transfer_count without counting them on every insert.
  IF NEW.seq < 1 OR NEW.seq > e.transfer_count THEN
    RAISE EXCEPTION 'accounting: entry % already has its % transfers (seq % is out of range)', NEW.entry_id, e.transfer_count, NEW.seq;
  END IF;
  IF EXISTS (
    SELECT 1 FROM accounting_periods
    WHERE ledger_id = NEW.ledger_id AND status = 'closed' AND ends_before > NEW.entry_date
  ) THEN
    RAISE EXCEPTION 'accounting: % is inside a closed period', NEW.entry_date;
  END IF;
  PERFORM accounting_transfer_side_ok(NEW.debit_account_id::bpchar, NEW.ledger_id::bpchar, NEW.currency::text, NEW.debit_party_type::text, NEW.debit_party_id::text);
  PERFORM accounting_transfer_side_ok(NEW.credit_account_id::bpchar, NEW.ledger_id::bpchar, NEW.currency::text, NEW.credit_party_type::text, NEW.credit_party_id::text);
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_transfers_insert_guard BEFORE INSERT ON accounting_transfers
  FOR EACH ROW EXECUTE FUNCTION accounting_transfers_insert_guard();

-- ---- Complete at commit --------------------------------------------------
-- Deferred: the header is inserted before its transfers. Balance is already
-- guaranteed per row; this proves none of the entry's rows is missing. An
-- entry purged later in the same transaction is gone, rows and all.
CREATE OR REPLACE FUNCTION accounting_entry_complete() RETURNS trigger AS $$
DECLARE
  n integer;
BEGIN
  IF NOT EXISTS (SELECT 1 FROM accounting_entries WHERE id = NEW.id) THEN
    RETURN NULL;
  END IF;
  SELECT count(*) INTO n FROM accounting_transfers WHERE entry_id = NEW.id;
  IF n <> NEW.transfer_count THEN
    RAISE EXCEPTION 'accounting: entry % has % of its % transfers', NEW.id, n, NEW.transfer_count;
  END IF;
  RETURN NULL;
END
$$ LANGUAGE plpgsql;

CREATE CONSTRAINT TRIGGER accounting_entries_complete AFTER INSERT ON accounting_entries
  DEFERRABLE INITIALLY DEFERRED
  FOR EACH ROW EXECUTE FUNCTION accounting_entry_complete();

-- ---- Accounts ------------------------------------------------------------
CREATE OR REPLACE FUNCTION accounting_accounts_guard() RETURNS trigger AS $$
DECLARE
  p record;
  cur bpchar; -- as the id: compared with text, every step up would scan all accounts
  depth integer := 0;
  below integer;
BEGIN
  -- An id names one account for good: deleted and re-inserted, it could
  -- come back as another type. Archive an account instead.
  IF TG_OP = 'DELETE' THEN
    IF accounting_purging(OLD.ledger_id::text) THEN
      RETURN OLD;
    END IF;
    RAISE EXCEPTION 'accounting: account % is never deleted; archive it instead', OLD.code;
  END IF;
  IF TG_OP = 'INSERT' AND accounting_purging(NEW.ledger_id::text) THEN
    RAISE EXCEPTION 'accounting: ledger % is being purged', NEW.ledger_id;
  END IF;
  IF TG_OP = 'UPDATE' THEN
    IF NEW.ledger_id <> OLD.ledger_id OR NEW.code <> OLD.code OR NEW.type <> OLD.type THEN
      RAISE EXCEPTION 'accounting: an account''s ledger, code and type never change; open a new account';
    END IF;
    -- A posting only share-locks the account, which does not make a
    -- REPEATABLE READ update fail to serialize: the checks below would read a
    -- snapshot without a transfer or child committed meanwhile.
    IF (NEW.is_postable, NEW.parties, NEW.fixed_currency, NEW.contra, NEW.never_negative)
         IS DISTINCT FROM (OLD.is_postable, OLD.parties, OLD.fixed_currency, OLD.contra, OLD.never_negative)
       AND current_setting('transaction_isolation') <> 'read committed' THEN
      RAISE EXCEPTION 'accounting: change account %''s posting rules under READ COMMITTED', OLD.code;
    END IF;
    -- Turning never_negative on only guards postings from now on, so it is
    -- allowed after use; turning it off is not.
    IF ((NEW.is_postable, NEW.parties, NEW.fixed_currency, NEW.contra)
          IS DISTINCT FROM (OLD.is_postable, OLD.parties, OLD.fixed_currency, OLD.contra)
        OR (OLD.never_negative AND NOT NEW.never_negative))
       AND EXISTS (SELECT 1 FROM accounting_transfers WHERE debit_account_id = OLD.id OR credit_account_id = OLD.id) THEN
      RAISE EXCEPTION 'accounting: account % has transfers; its posting rules are fixed', OLD.id;
    END IF;
    IF NEW.never_negative AND NOT OLD.never_negative
       AND EXISTS (SELECT 1 FROM accounting_ledgers WHERE id = OLD.ledger_id AND exchange_account = OLD.code) THEN
      RAISE EXCEPTION 'accounting: account % is its ledger''s exchange account, which is never never_negative', OLD.code;
    END IF;
    -- Its years could never close again: a loss takes it below zero.
    IF NEW.never_negative AND NOT OLD.never_negative
       AND EXISTS (SELECT 1 FROM accounting_entries WHERE ledger_id = OLD.ledger_id AND source_type = 'accounting_fiscal_year'
                     AND meta->>'retained_earnings' = OLD.code) THEN
      RAISE EXCEPTION 'accounting: account % takes the year-end close; it is never never_negative', OLD.code;
    END IF;
    -- The row is locked before this runs, and a child insert share-locks
    -- its parent: a concurrent child is seen here, or sees this change.
    IF NEW.is_postable AND NOT OLD.is_postable
       AND EXISTS (SELECT 1 FROM accounting_accounts WHERE parent_id = OLD.id) THEN
      RAISE EXCEPTION 'accounting: account % has child accounts; a parent stays a group account', OLD.id;
    END IF;
  END IF;

  IF NEW.parent_id IS NOT NULL AND (TG_OP = 'INSERT' OR NEW.parent_id IS DISTINCT FROM OLD.parent_id) THEN
    SELECT ledger_id, type, is_postable INTO p FROM accounting_accounts WHERE id = NEW.parent_id FOR SHARE;
    IF p.ledger_id IS DISTINCT FROM NEW.ledger_id OR p.type IS DISTINCT FROM NEW.type OR p.is_postable THEN
      RAISE EXCEPTION 'accounting: a parent must be a group account of the same ledger and type';
    END IF;
    -- Walk up, share-locking each ancestor: two concurrent re-parentings
    -- that would close a loop wait for (or deadlock on) each other instead
    -- of each missing the other's change.
    cur := NEW.parent_id;
    WHILE cur IS NOT NULL LOOP
      depth := depth + 1;
      IF cur = NEW.id THEN
        RAISE EXCEPTION 'accounting: account parents may not form a cycle';
      END IF;
      IF depth > 64 THEN
        RAISE EXCEPTION 'accounting: account parents nest at most 64 levels deep';
      END IF;
      SELECT parent_id INTO cur FROM accounting_accounts WHERE id = cur FOR SHARE;
    END LOOP;
    -- A moved account brings its subtree along: its deepest descendant
    -- counts too.
    IF TG_OP = 'UPDATE' THEN
      WITH RECURSIVE sub(id, d) AS (
        SELECT id, 1 FROM accounting_accounts WHERE parent_id = NEW.id
        UNION ALL
        SELECT a.id, sub.d + 1 FROM accounting_accounts a JOIN sub ON a.parent_id = sub.id WHERE sub.d <= 64
      )
      SELECT coalesce(max(d), 0) INTO below FROM sub;
      IF depth + below > 64 THEN
        RAISE EXCEPTION 'accounting: account parents nest at most 64 levels deep';
      END IF;
    END IF;
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_accounts_guard BEFORE INSERT OR UPDATE OR DELETE ON accounting_accounts
  FOR EACH ROW EXECUTE FUNCTION accounting_accounts_guard();

-- ---- Ledgers -------------------------------------------------------------
-- The settings that give the ledger's rows their meaning (see Ledger::booted).
CREATE OR REPLACE FUNCTION accounting_ledgers_guard() RETURNS trigger AS $$
BEGIN
  IF (NEW.base_currency, NEW.timezone, NEW.starts_on, NEW.calendar, NEW.fiscal_year_start_month, NEW.exchange_account)
       IS NOT DISTINCT FROM (OLD.base_currency, OLD.timezone, OLD.starts_on, OLD.calendar, OLD.fiscal_year_start_month, OLD.exchange_account) THEN
    RETURN NEW;
  END IF;
  -- As for accounts: a posting only share-locks the ledger, so only a fresh
  -- snapshot sees an entry committed meanwhile.
  IF current_setting('transaction_isolation') <> 'read committed' THEN
    RAISE EXCEPTION 'accounting: change a ledger''s settings under READ COMMITTED';
  END IF;
  IF (NEW.base_currency, NEW.timezone) IS DISTINCT FROM (OLD.base_currency, OLD.timezone)
     AND EXISTS (SELECT 1 FROM accounting_entries WHERE ledger_id = OLD.id) THEN
    RAISE EXCEPTION 'accounting: a ledger with entries keeps its base currency and timezone';
  END IF;
  IF NEW.starts_on <> OLD.starts_on AND (
       EXISTS (SELECT 1 FROM accounting_periods WHERE ledger_id = OLD.id AND status = 'closed')
       OR EXISTS (SELECT 1 FROM accounting_entries WHERE ledger_id = OLD.id AND entry_date < NEW.starts_on)) THEN
    RAISE EXCEPTION 'accounting: the books start moves only while no period is hard-closed, and never past an entry';
  END IF;
  IF (NEW.calendar, NEW.fiscal_year_start_month) IS DISTINCT FROM (OLD.calendar, OLD.fiscal_year_start_month)
     AND EXISTS (SELECT 1 FROM accounting_periods WHERE ledger_id = OLD.id) THEN
    RAISE EXCEPTION 'accounting: a ledger with periods keeps its calendar and fiscal year start';
  END IF;
  IF NEW.exchange_account IS DISTINCT FROM OLD.exchange_account AND EXISTS (
       SELECT 1 FROM accounting_accounts a
        WHERE a.ledger_id = OLD.id AND a.code = OLD.exchange_account
          AND EXISTS (SELECT 1 FROM accounting_transfers t WHERE t.debit_account_id = a.id OR t.credit_account_id = a.id)) THEN
    RAISE EXCEPTION 'accounting: the exchange account % has transfers; it stays the exchange account', OLD.exchange_account;
  END IF;
  IF NEW.exchange_account IS DISTINCT FROM OLD.exchange_account AND EXISTS (
       SELECT 1 FROM accounting_accounts a
        WHERE a.ledger_id = OLD.id AND a.code = NEW.exchange_account
          AND EXISTS (SELECT 1 FROM accounting_transfers t WHERE t.debit_account_id = a.id OR t.credit_account_id = a.id)) THEN
    RAISE EXCEPTION 'accounting: account % has transfers; only an unused account becomes the exchange account', NEW.exchange_account;
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_ledgers_guard BEFORE UPDATE ON accounting_ledgers
  FOR EACH ROW EXECUTE FUNCTION accounting_ledgers_guard();

-- ---- Currencies ----------------------------------------------------------
-- A currency nothing uses can be deleted (a typo); once a ledger, account or
-- transfer uses it, the RESTRICT foreign keys refuse the delete.
CREATE OR REPLACE FUNCTION accounting_currencies_guard() RETURNS trigger AS $$
BEGIN
  IF NEW.code <> OLD.code OR NEW.decimals <> OLD.decimals THEN
    RAISE EXCEPTION 'accounting: a currency''s code and decimals never change';
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_currencies_guard BEFORE UPDATE ON accounting_currencies
  FOR EACH ROW EXECUTE FUNCTION accounting_currencies_guard();

-- ---- Periods -------------------------------------------------------------
-- open <-> soft_closed, and either -> closed. Closed is final.
CREATE OR REPLACE FUNCTION accounting_periods_guard() RETURNS trigger AS $$
BEGIN
  IF TG_OP = 'DELETE' THEN
    -- A soft close or reopen on record is the only close history kept.
    IF accounting_purging(OLD.ledger_id::text)
       OR (OLD.status = 'open' AND OLD.soft_closed_at IS NULL AND OLD.reopened_at IS NULL) THEN
      RETURN OLD;
    END IF;
    RAISE EXCEPTION 'accounting: % period % cannot be deleted; only an open period that was never soft-closed can', OLD.status, OLD.key;
  END IF;
  IF TG_OP = 'INSERT' THEN
    IF NEW.status <> 'open'
       OR num_nonnulls(NEW.soft_closed_at, NEW.soft_closed_by_type, NEW.soft_closed_by_id,
                       NEW.reopened_at, NEW.reopened_by_type, NEW.reopened_by_id, NEW.closed_by_type, NEW.closed_by_id) > 0 THEN
      RAISE EXCEPTION 'accounting: a period is created open, with no close or reopen on record';
    END IF;
    IF accounting_purging(NEW.ledger_id::text) THEN
      RAISE EXCEPTION 'accounting: ledger % is being purged', NEW.ledger_id;
    END IF;
    -- Periods tile time: an entry belongs to exactly one. (The same key is
    -- the unique index's business, so INSERT ... ON CONFLICT still works.)
    -- Inserts of one ledger's periods take turns, so the check below sees a
    -- racing insert once it commits. Only with a fresh snapshot: under
    -- REPEATABLE READ it would miss a period committed after the snapshot.
    IF current_setting('transaction_isolation') <> 'read committed' THEN
      RAISE EXCEPTION 'accounting: create period % under READ COMMITTED (or ahead of time with preparePeriods())', NEW.key;
    END IF;
    -- The two-key form keeps this lock apart from single-key advisory locks
    -- an application takes. Every path that creates a period holds the
    -- ledger row lock first, so this comes after it in the lock order.
    PERFORM pg_advisory_xact_lock(hashtext('accounting_periods'), hashtext(NEW.ledger_id::text));
    IF EXISTS (
      SELECT 1 FROM accounting_periods
      WHERE ledger_id = NEW.ledger_id AND key <> NEW.key
        AND starts_on < NEW.ends_before AND NEW.starts_on < ends_before
    ) THEN
      RAISE EXCEPTION 'accounting: period % overlaps another period', NEW.key;
    END IF;
    RETURN NEW;
  END IF;
  IF OLD.status = 'closed' THEN
    RAISE EXCEPTION 'accounting: period % is closed and final; corrections post into an open period', OLD.key;
  END IF;
  IF NEW.status = 'closed' AND current_setting('transaction_isolation') <> 'read committed' THEN
    -- The counts below would read a snapshot from before the ledger wait.
    RAISE EXCEPTION 'accounting: close period % under READ COMMITTED', OLD.key;
  END IF;
  IF NEW.status <> OLD.status THEN
    -- The posting/close lock, for a raw close or reopen too: a reopen's check
    -- for a later hard close must wait for one in flight. PostgreSQL has locked this
    -- period row before the trigger runs, so a raw close that did not lock
    -- the ledger first (as the package does) can deadlock with a posting in
    -- flight into this period, which holds the ledger and then needs this
    -- row; one of the two is aborted. With the ledger locked first, an entry
    -- in flight commits first (and is counted), or waits and is refused by
    -- the entry guard.
    PERFORM 1 FROM accounting_ledgers WHERE id = NEW.ledger_id FOR UPDATE;
  END IF;
  IF NEW.status IN ('soft_closed', 'closed') AND NEW.status <> OLD.status THEN
    -- A new version of the ledger row, not only a lock: a REPEATABLE READ
    -- posting whose snapshot predates this close then fails to serialize on
    -- its ledger lock, whichever period it posts into.
    UPDATE accounting_ledgers SET name = name WHERE id = NEW.ledger_id;
  END IF;
  -- Who and when: a transition writes its own record, stamped with the
  -- database clock (UTC) once the ledger lock is held; every other record
  -- stays as it was. A transition that leaves the previous record as it was
  -- (a raw status update) names nobody, not the previous actor.
  IF NEW.status = 'soft_closed' AND OLD.status <> 'soft_closed' THEN
    IF (NEW.soft_closed_at, NEW.soft_closed_by_type, NEW.soft_closed_by_id)
       IS NOT DISTINCT FROM (OLD.soft_closed_at, OLD.soft_closed_by_type, OLD.soft_closed_by_id) THEN
      NEW.soft_closed_by_type := NULL;
      NEW.soft_closed_by_id := NULL;
    END IF;
    NEW.soft_closed_at := clock_timestamp() AT TIME ZONE 'UTC';
  ELSIF (NEW.soft_closed_at, NEW.soft_closed_by_type, NEW.soft_closed_by_id)
        IS DISTINCT FROM (OLD.soft_closed_at, OLD.soft_closed_by_type, OLD.soft_closed_by_id) THEN
    RAISE EXCEPTION 'accounting: period % keeps its soft-close record; only a soft close writes it', OLD.key;
  END IF;
  IF NEW.status = 'open' AND OLD.status = 'soft_closed' THEN
    IF (NEW.reopened_at, NEW.reopened_by_type, NEW.reopened_by_id)
       IS NOT DISTINCT FROM (OLD.reopened_at, OLD.reopened_by_type, OLD.reopened_by_id) THEN
      NEW.reopened_by_type := NULL;
      NEW.reopened_by_id := NULL;
    END IF;
    NEW.reopened_at := clock_timestamp() AT TIME ZONE 'UTC';
  ELSIF (NEW.reopened_at, NEW.reopened_by_type, NEW.reopened_by_id)
        IS DISTINCT FROM (OLD.reopened_at, OLD.reopened_by_type, OLD.reopened_by_id) THEN
    RAISE EXCEPTION 'accounting: period % keeps its reopen record; only a reopen writes it', OLD.key;
  END IF;
  IF NEW.status = 'closed' THEN
    NEW.closed_at := clock_timestamp() AT TIME ZONE 'UTC';
  ELSIF num_nonnulls(NEW.closed_by_type, NEW.closed_by_id) > 0 THEN
    RAISE EXCEPTION 'accounting: period % is not closed and has no closer', OLD.key;
  END IF;
  IF NEW.status = 'closed' THEN
    -- The certificate must be exactly what the period holds: balances roll
    -- forward from it, so a forged one would change every later balance.
    IF NEW.entry_count IS DISTINCT FROM (SELECT count(*) FROM accounting_entries WHERE period_id = NEW.id) THEN
      RAISE EXCEPTION 'accounting: period % closes with a wrong entry count', OLD.key;
    END IF;
    IF NOT accounting_certificate_matches(NEW.id) THEN
      RAISE EXCEPTION 'accounting: period % closes with a certificate that does not match its entries', OLD.key;
    END IF;
  END IF;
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

CREATE TRIGGER accounting_periods_guard BEFORE INSERT OR UPDATE OR DELETE ON accounting_periods
  FOR EACH ROW EXECUTE FUNCTION accounting_periods_guard();

-- Certificate rows are written only while their period is being closed,
-- never into a period that is already closed. FOR SHARE: a close in flight
-- updates the period row, so this insert waits for it and sees it closed, or
-- the close waits for this insert and finds the row in its certificate check.
CREATE OR REPLACE FUNCTION accounting_period_balances_insert_guard() RETURNS trigger AS $$
DECLARE
  p record;
BEGIN
  SELECT ledger_id, status INTO p FROM accounting_periods WHERE id = NEW.period_id FOR SHARE;
  IF p.status = 'closed' THEN
    RAISE EXCEPTION 'accounting: the certificate of a closed period is final';
  END IF;
  IF accounting_purging(p.ledger_id::text) THEN
    RAISE EXCEPTION 'accounting: ledger % is being purged', p.ledger_id;
  END IF;
  RETURN NEW;
END
$$ LANGUAGE plpgsql;

CREATE TRIGGER accounting_period_balances_insert_guard BEFORE INSERT ON accounting_period_balances
  FOR EACH ROW EXECUTE FUNCTION accounting_period_balances_insert_guard();

-- Every function above, by name: an application's own accounting_* function
-- keeps its search_path. (A test fails when one is missing here.)
DO $$
DECLARE
  f regprocedure;
BEGIN
  FOR f IN SELECT p.oid::regprocedure FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname = current_schema() AND p.proname IN (
              'accounting_purging',
              'accounting_refuse_change',
              'accounting_refuse_truncate',
              'accounting_sequences_guard',
              'accounting_certificate_matches',
              'accounting_purge_complete',
              'accounting_entries_insert_guard',
              'accounting_transfer_side_ok',
              'accounting_transfers_insert_guard',
              'accounting_entry_complete',
              'accounting_accounts_guard',
              'accounting_ledgers_guard',
              'accounting_currencies_guard',
              'accounting_periods_guard',
              'accounting_period_balances_insert_guard') LOOP
    EXECUTE format('ALTER FUNCTION %s SET search_path = pg_catalog, %I, pg_temp', f, current_schema());
  END LOOP;
END
$$;
SQL);
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());
        if ($db->getDriverName() !== 'pgsql') {
            return;
        }
        // Without these guards the next migration's rollback would erase the
        // books: refuse as it does (test suites roll back after every test).
        if (! app()->runningUnitTests() && $db->table('accounting_ledgers')->exists()) {
            throw new \RuntimeException('The accounting tables hold ledgers: erase each one with Accounting::purgeLedger() before rolling back.');
        }

        $db->unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS accounting_period_balances_insert_guard ON accounting_period_balances;
DROP FUNCTION IF EXISTS accounting_period_balances_insert_guard();
DROP TRIGGER IF EXISTS accounting_periods_guard ON accounting_periods;
DROP TRIGGER IF EXISTS accounting_currencies_guard ON accounting_currencies;
DROP TRIGGER IF EXISTS accounting_ledgers_guard ON accounting_ledgers;
DROP TRIGGER IF EXISTS accounting_accounts_guard ON accounting_accounts;
DROP TRIGGER IF EXISTS accounting_entries_complete ON accounting_entries;
DROP TRIGGER IF EXISTS accounting_transfers_insert_guard ON accounting_transfers;
DROP TRIGGER IF EXISTS accounting_entries_insert_guard ON accounting_entries;
DROP TRIGGER IF EXISTS accounting_period_balances_append_only ON accounting_period_balances;
DROP TRIGGER IF EXISTS accounting_period_balances_purged ON accounting_period_balances;
DROP TRIGGER IF EXISTS accounting_periods_purged ON accounting_periods;
DROP TRIGGER IF EXISTS accounting_sequences_purged ON accounting_sequences;
DROP TRIGGER IF EXISTS accounting_accounts_purged ON accounting_accounts;
DROP TRIGGER IF EXISTS accounting_transfers_purged ON accounting_transfers;
DROP TRIGGER IF EXISTS accounting_entries_purged ON accounting_entries;
DROP FUNCTION IF EXISTS accounting_purge_complete();
DROP FUNCTION IF EXISTS accounting_certificate_matches(bpchar);
DROP TRIGGER IF EXISTS accounting_sequences_guard ON accounting_sequences;
DROP FUNCTION IF EXISTS accounting_sequences_guard();
DROP TRIGGER IF EXISTS accounting_sequences_no_truncate ON accounting_sequences;
DROP TRIGGER IF EXISTS accounting_periods_no_truncate ON accounting_periods;
DROP TRIGGER IF EXISTS accounting_period_balances_no_truncate ON accounting_period_balances;
DROP TRIGGER IF EXISTS accounting_transfers_no_truncate ON accounting_transfers;
DROP TRIGGER IF EXISTS accounting_entries_no_truncate ON accounting_entries;
DROP FUNCTION IF EXISTS accounting_refuse_truncate();
DROP TRIGGER IF EXISTS accounting_transfers_append_only ON accounting_transfers;
DROP TRIGGER IF EXISTS accounting_entries_append_only ON accounting_entries;
DROP FUNCTION IF EXISTS accounting_periods_guard();
DROP FUNCTION IF EXISTS accounting_currencies_guard();
DROP FUNCTION IF EXISTS accounting_ledgers_guard();
DROP FUNCTION IF EXISTS accounting_accounts_guard();
DROP FUNCTION IF EXISTS accounting_entry_complete();
DROP FUNCTION IF EXISTS accounting_transfers_insert_guard();
DROP FUNCTION IF EXISTS accounting_transfer_side_ok(bpchar, bpchar, text, text, text);
DROP FUNCTION IF EXISTS accounting_entries_insert_guard();
DROP FUNCTION IF EXISTS accounting_refuse_change();
DROP FUNCTION IF EXISTS accounting_purging(text);
ALTER TABLE accounting_periods DROP CONSTRAINT IF EXISTS accounting_periods_closed_check;
ALTER TABLE accounting_periods DROP CONSTRAINT IF EXISTS accounting_periods_range_check;
ALTER TABLE accounting_periods DROP CONSTRAINT IF EXISTS accounting_periods_status_check;
ALTER TABLE accounting_periods DROP CONSTRAINT IF EXISTS accounting_periods_entry_count_check;
ALTER TABLE accounting_period_balances DROP CONSTRAINT IF EXISTS accounting_period_balances_base_check;
ALTER TABLE accounting_balance_locks DROP CONSTRAINT IF EXISTS accounting_balance_locks_version_check;
ALTER TABLE accounting_sequences DROP CONSTRAINT IF EXISTS accounting_sequences_next_value_check;
ALTER TABLE accounting_accounts DROP CONSTRAINT IF EXISTS accounting_accounts_type_check;
ALTER TABLE accounting_currencies DROP CONSTRAINT IF EXISTS accounting_currencies_code_check;
ALTER TABLE accounting_currencies DROP CONSTRAINT IF EXISTS accounting_currencies_decimals_check;
SQL);
    }
};
