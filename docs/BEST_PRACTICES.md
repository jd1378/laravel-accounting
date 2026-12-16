# Designing an accounting database: best practices

A field guide for engineers who build the database behind a general ledger: SaaS billing, marketplaces, POS, ERP-lite, tenant bookkeeping. It is distilled from studying a production double-entry system and from standard accounting and database practice. Every rule says **why**, because the why is what lets you decide the cases this guide does not cover.

Conventions: **MUST** means a violation produces wrong books or an exploitable hole. **SHOULD** means the default to deviate from only with a written reason. Section 20 lists patterns worth copying from the studied system.

The companion Laravel package in this repository implements most of these rules. [ARCHITECTURE.md](ARCHITECTURE.md) maps each rule to code.

---

## Contents

1. [First principles](#1-first-principles)
2. [The journal: data model](#2-the-journal-data-model)
3. [Chart of accounts](#3-chart-of-accounts)
4. [Money](#4-money)
5. [Time and dates](#5-time-and-dates)
6. [Immutability and corrections](#6-immutability-and-corrections)
7. [Posting: idempotency and pipelines](#7-posting-idempotency-and-pipelines)
8. [Periods and closing](#8-periods-and-closing)
9. [Document numbering](#9-document-numbering)
10. [Defense in depth and invariants](#10-defense-in-depth-and-invariants)
11. [Multi-tenancy](#11-multi-tenancy)
12. [Concurrency](#12-concurrency)
13. [Reporting and balances](#13-reporting-and-balances)
14. [Accruals, open items and other subledgers](#14-accruals-open-items-and-other-subledgers)
15. [Inventory valuation and COGS](#15-inventory-valuation-and-cogs)
16. [Tax and e-invoicing](#16-tax-and-e-invoicing)
17. [Bank reconciliation](#17-bank-reconciliation)
18. [Offline clients and sync: keep them out of the ledger](#18-offline-clients-and-sync-keep-them-out-of-the-ledger)
19. [Retention, erasure, audit and testing](#19-retention-erasure-audit-and-testing)
20. [Lessons from the studied system](#20-lessons-from-the-studied-system)
21. [Checklist](#21-checklist)

---

## 1. First principles

1. **The journal is the only source of truth for money.** Every monetary balance (an account, a P&L line, a customer's debt) MUST be derivable from journal lines alone. Subledger detail that the journal does not hold, such as due dates, payment-to-invoice allocations, quantities and taxable bases, lives in its own tables and MUST reconcile to the journal. Everything else (cached balances, summary tables, document totals) is a projection that can be rebuilt and checked against the journal.
2. **The books balance by construction, not by discipline.** The structure of the data MUST make an unbalanced entry impossible to commit, not merely unlikely.
3. **History is never edited.** A posted entry is a fact about what the business recorded at a time. Corrections are new facts that reference the old ones (section 6).
4. **Every write is idempotent.** Networks retry, queues redeliver, users double-click, deploys restart workers mid-job. Posting the same business event twice MUST be impossible, not just checked for (section 7).
5. **The database enforces what the application promises.** Application code has bugs, old releases, and humans with psql at 2am. Rules that protect the books MUST also live in constraints and triggers (section 10).
6. **A balanced trial balance proves almost nothing.** A double payout, a payout to the wrong customer, or revenue booked to the wrong account are all perfectly balanced. Correctness needs narrow, domain-specific invariants checked continuously (section 10.3).

---

## 2. The journal: data model

### 2.1 Entries of balanced transfers (recommended)

```
entries    (id, ledger_id, period_id, number, entry_date, description,
            source_type, source_id, purpose, fingerprint, transfer_count,
            reverses_entry_id, is_adjustment, actor, created_at)
transfers  (id, entry_id, ledger_id, entry_date, seq,
            debit_account_id,  debit_party_type,  debit_party_id,
            credit_account_id, credit_party_type, credit_party_id,
            currency, amount, base_amount, kind, debit_memo, credit_memo)
```

An **entry** is one business event (an invoice, a payment, a payroll run). A **transfer** moves a positive amount from one account (credit) to another (debit). Every transfer row balances by construction: one number, two sides. The database checks each row on its own (`amount >= 0`, the two sides differ), so a half-written or mistyped row cannot exist. An entry holds as many transfers as it needs, and all of them commit or none do.

This is the model of TigerBeetle (its "linked transfers" are the entry) and of the classic `(debit_account, credit_account, amount)` tables. It keeps the structural guarantee of those designs and adds the one thing they lack: a header that says which rows form one event, with its idempotency key, date, period and author.

**Write lines, store transfers.** People think of an invoice as lines: receivable up 110, sales up 100, tax up 10. Make that the only way to write: each line says an account goes **up** or **down** by an amount; the ledger knows each account's type, decides debit or credit, checks the lines balance, and pairs them into transfers (receivable ← sales 100, receivable ← tax 10). Nobody types "debit" or "credit", and nobody chooses pairs. One way to write means one way to get it wrong, and the error message can show the journal it would have produced.

Pair deterministically: per currency, sort the lines by a key of their own content (side, account, party, amounts, memo), then match debits to credits in that order. The same lines then always give the same transfers, whatever order they were written in, so replays and reversals compare cleanly. **The pairing carries no meaning.** "Receivable ← sales 100" does not say the tax was not part of the sale, and one written line may be stored over several transfers. Reports that need a line or the other side of one (statements, audit trails, reconciliation) sum the sides per entry, account, party and currency, and read the counter-accounts from the whole **entry**, never from a transfer's pairing.

In the rest of this guide a **line** means one account's side of the journal: the sides of an entry summed per account, party and currency (section 2.3), or one row in the header + lines model. Every rule holds in both. Nothing outside the ledger should key on a transfer's id or sequence number: they identify a pairing, not a line.

### 2.2 Header + signed lines, and why we did not choose it

The textbook ERP model stores one row per line with a signed amount and checks `SUM(amount) = 0` per entry at commit (a deferred constraint). It is equally valid; most audited ERPs use it. Compared to transfers:

| | Header + signed lines | Header + balanced transfers |
|---|---|---|
| Unbalanced entry possible in storage? | Only until commit; a deferred check (PostgreSQL) or software (MySQL) refuses it | No: every row balances |
| Guarantee on MySQL / SQLite | Software only | Row CHECKs on MySQL; on SQLite (no CHECKs on an existing table) the invariant checker reports the same rules |
| Rows per compound entry | One per line | About one per line, more where lines of one currency carry different rates, plus the generated exchange rows (a plain exchange of two lines: 2) |
| "Which accounts were on the other side?" | Read the entry | Read the entry (not the pairing) |
| Multi-currency | Line carries currency, amount, base amount | Same, per transfer |
| Balance query | `SUM(amount)` | `SUM` over a two-sided view (debit side +, credit side −) |

The extra rows are the price of exact lines without multiplication: where lines of one currency carry different rates, the pairing stores a row that moves units at base 0 next to a row that moves only base value. Each is harmless in a sum and meaningless alone.

What the transfer model does **not** buy: it does not stop a wrong account, a wrong amount, a double posting or a missing row. Those need the same idempotency key, account rules and invariant checks either way (sections 7 and 10). The real gain is narrower and still worth having: an unbalanced row cannot be stored by any writer, on any database with these CHECKs, at any isolation level, and you need no deferred trigger to get there.

The completeness of an entry ("all its transfers are there") still needs one check: store `transfer_count` on the header and verify the count at commit (deferred trigger on PostgreSQL, invariant job everywhere). A missing transfer leaves every remaining row balanced, so this check is what catches a writer that stopped halfway outside a transaction.

### 2.3 Unsigned amounts, signed views

Store `amount` (and `base_amount`) **unsigned** on the transfer; the side is in the column name. Read through a view that unfolds each transfer into two signed rows: the debit side `+amount`, the credit side `-amount`, each with its account, party and memo. Leave the pairing partner out of the view: a column that names it invites reports that depend on the pairing. Then:

- a balance is `SUM(amount)` over the view for one account;
- presentation converts to a *natural* balance (positive when an account holds what its type normally holds; reversed for contra accounts);
- nothing else in the code base needs to know there are two sides per row.

What you MUST NOT do is store a positive amount plus a free-text "side" without a constraint on the side.

### 2.4 Required columns and why

| Column | Why |
|---|---|
| `entry_date` (DATE) | The **accounting** date the entry belongs to; drives periods and reports. |
| `created_at` (timestamp) | The **recorded** time, in UTC; drives audit. Stamp it from the database clock when the row is written (not when its transaction began), so it follows the entry number. It is not how a write behind a close is detected: the certificate is (sections 8.4 and 10.3). |
| `source_type`, `source_id`, `purpose` | Idempotency key and audit link to the business document (section 7). |
| `reverses_entry_id` | Links a correction to what it corrects (section 6). |
| `actor_type`, `actor_id` | Who caused it (user, admin, system job). Null only for system postings, and then `source_*` says why. |
| `transfer_count` | Lets the database refuse an entry with a transfer missing or added later (section 10.2). |
| `ledger_id` on **transfers** too | Tenant-scoped indexes and a composite foreign key that makes a cross-tenant row impossible (section 11). |
| `entry_date` on **transfers** too | Balances and statements become single-index range scans; a composite foreign key keeps it equal to the header's. |
| party per side | The subledger dimension (customer, supplier, user) for control accounts (section 3.3). Each side has its own: a payment from a customer to the bank has a party on one side only. |
| `kind` | Tells generated rows (exchange, rounding, revaluation, closing) apart from business rows. |

### 2.5 Dimensions

Analytic dimensions (cost centre, branch, project, sales channel) SHOULD be **columns or a dimension table**, not new accounts. Multiplying accounts by dimensions ("Sales - Branch A - Delivery") explodes the chart and makes cross-cutting reports impossible. The studied system put a sales channel id on the row, which is the right instinct.

In a transfer model a per-line dimension must be part of the line the ledger pairs on, like the party, or the pairing scrambles it across transfers; it shapes immutable rows, so it belongs in the core schema from the start. A dimension of the whole entry is simpler: keep it in a table of your own keyed by the entry id and written in the same transaction, or in the entry's metadata with an expression index. The companion package has no per-line dimension beyond the party.

---

## 3. Chart of accounts

### 3.1 Types and direction

Exactly five types: **asset, liability, equity, revenue, expense**. Normal side: assets and expenses are debit-normal; liabilities, equity and revenue are credit-normal. Decide direction in **one exhaustive function** (a `match`/`switch` with no default). A sixth type then becomes a compile or runtime error, not a silently wrong sign.

Contra accounts (sales returns, accumulated depreciation, allowance for doubtful debts) keep their parent's type and carry the opposite balance. Do not invent "contra" types; mark them with an `is_contra` flag. Where lines say "up" and "down" (section 2.1), the flag decides the side: a contra account goes up on the side opposite its type, its natural balance is reported with that sign, and a never-negative limit reads it that way. So the flag is a posting rule, frozen once the account is used, not a display setting. It does not link the account to the one it offsets: to net an asset against its accumulated depreciation, sum the debit-positive totals of both (never their natural balances, whose signs differ).

Five types are enough for the books to balance, but not for statements. Add a **subtype** (current vs non-current asset and liability, cash and cash equivalents, cost of sales vs operating expense, other income) and a **cash-flow category** (operating, investing, financing). Without them you cannot produce a classified balance sheet or a cash-flow statement.

### 3.2 Codes are identities

- `(ledger_id, code)` MUST be unique. Code, type and ledger MUST be immutable once created (DB trigger). Renaming is fine; re-typing an account with history rewrites every report that ever included it.
- Reserve code ranges by type (1xxx assets, 2xxx liabilities...). A raw SQL dump is then readable without joins, and the same code means the same thing in every environment and tenant.
- Accounts the code posts to automatically (cash, receivables, VAT payable, COGS) SHOULD carry a stable **system code** that the posting rules look up, separate from what users edit. The user can rename "Cash" to "Petty cash" without breaking the POS posting. In the companion package the code is that stable key (immutable) and the name is the editable label.
- Never delete an account with lines (FK `RESTRICT`). **Archive** it: new postings are refused, but reversals of old entries are still allowed (otherwise archiving blocks corrections), and so are the entries that restate balances already there (revaluation, the year-end close). Archive an account once its balance is zero, so nothing is left for those to restate. The rule is the application's: the database does not refuse rows on an archived account, because those system entries must still write them.

### 3.3 Group, posting and control accounts

- **Group (header) accounts** exist only to structure the chart for reports that roll up into them. Lines MUST NOT reference them: a trigger checks `is_postable`. A balance read of a group account must refuse (or sum its subtree), never return a silent zero; this package refuses it and leaves the roll-up to your reports (`parent_id`).
- **Control accounts** (receivables, payables, customer deposits) summarize a subledger. Model the subledger as **the lines themselves with a party dimension**: require `party_id` on every line of a control account. The customer statement is then a filtered query on the same journal, and "subledger total = control balance" holds by construction.

Marking control accounts "not postable, balance derived from a separate subledger store" instead is consistent, but it creates a second source of truth that must be reconciled. Prefer the party dimension.

- Flipping `is_postable` or the party rule on an account that already has lines MUST be refused, or historical lines silently violate the new rule.

### 3.4 Seeding

Seed the chart from **one declarative list** and make seeding idempotent (`insert ... on conflict do nothing`). Refuse a list entry with an unknown key or a non-boolean flag (a typo must not create a wallet without its never-negative rule), and refuse one whose posting rules differ from the existing account: silently keeping the old rules hides the drift. A test SHOULD assert that the list in code and the rows in the database never drift. The studied system had such a test, and it is cheap insurance.

---

## 4. Money

### 4.1 Representation

- Store amounts as **integers in the currency's minor unit** (`BIGINT`): cents for USD, rials for IRR. MUST NOT use floats, at any layer, including JSON payloads.
- Store the **statutory** unit. Where everyday prices use a different unit from the legal one (a colloquial unit worth 10 legal units, or an old unit kept after a redenomination), statutory books, tax returns and e-invoices use the legal unit. A ledger kept in the display unit cannot feed e-invoicing without conversion and invites ×10 errors.
- `NUMERIC(p, s)` is acceptable in the database, but then every language boundary must use a decimal type. Integers are harder to get wrong.
- The currency belongs to the **ledger** (single-currency books) or the **line** (multi-currency, section 4.5). Never infer it. Its scale (decimals) belongs to a currency registry, and is permanent once a row uses the currency: changing it would rescale every stored amount. The companion package keeps one registry per database and never formats amounts; read the decimals from it to display them. A wrong scale is fixed with a new currency code and a reclassifying entry.
- Put a **sanity cap** on a line amount (config), set to the largest line the business can really post. Set that tight, a mistyped extra six zeros becomes a validation error instead of a row that needs a reversal and an explanation to an auditor; a cap far above real amounts only guards against overflow.
- Guard overflow: Σ of many large `BIGINT`s can exceed 2^63. In PHP the sum silently becomes a float, so check `is_int()`. In SQL, `SUM(bigint)` returns `numeric` in PostgreSQL, so cast deliberately.

### 4.2 Quantities and rates are money-adjacent

Unit costs, quantities and exchange rates are **not** money, but every money amount derived from them inherits their errors. Stored as `DOUBLE PRECISION` and accumulated with `+=`, they make inventory value drift from the general ledger by float error and by un-tracked rounding.

Use `NUMERIC` for quantities and unit costs, and round **once**, at the point where an amount enters the journal.

### 4.3 Rounding

- Pick **one** rounding mode per jurisdiction or product: half away from zero (common in invoicing law) or half-even (banker's). Implement it **once**. Two code paths that round negatives differently (`Math.round(x)` rounds -2.5 to -2; `sign(x) * round(|x|)` gives -3) give penny drift that no single entry explains.
- When splitting a total into parts (VAT across lines, a discount across items, a payment across invoices), use **largest-remainder allocation** so the parts sum exactly to the whole. Never round each part independently and hope.
- Round at the boundary of **one document**, not per batch. Flooring tax once per voucher loses up to one unit on each. Instead, compute tax per document line, store it, and sum stored values.
- If a residue is unavoidable (FX, legacy imports), post it explicitly and visibly, never as a silent plug: either to a **rounding-difference account** with its own source key, or, for conversion rounding inside a multi-currency entry, on the trading account in the same entry, tagged as rounding and bounded per line (section 4.5; the companion package does the latter, on its exchange account).

### 4.4 Gross vs net

Two different questions hide behind "gross vs net":

- **Principal vs agent** (the material one, for marketplaces and delivery platforms). If you are the agent, revenue is your **commission**, and the rest is a liability to the merchant. If you are the principal, revenue is the full order value and the platform fee is an expense. This changes reported revenue by an order of magnitude. Decide it per revenue stream, document it, and encode it in the posting rules.
- **Discount presentation.** Reported revenue is the transaction price, net of discounts. Booking list price to sales plus a separate discounts contra-revenue account is internal detail that preserves information; the studied POS did this. Present the net figure, and do not mix conventions across channels.

### 4.5 Multi-currency

Decide early. Lines are immutable, so adding currency columns after go-live means rewriting rows your own triggers forbid touching. If the business will ever hold more than one currency (a USDT wallet next to a rial bank account is enough), build the columns in from the start, even if only one currency is used at first.

**Vocabulary.**

- **FX** is short for *foreign exchange*: converting between currencies, and the rates used for it.
- An **FX gain or loss** is profit or loss that comes only from a rate changing.
- An **amount** is how much of a currency something is: 1 BTC, 60,000 USD. This section also calls it *units*.
- A **base amount** is what an amount is worth in the books' one measuring currency, the **base currency**. This section also calls it *value*.

**Why everything is measured in one currency.** 1 BTC and 1 USD cannot be added, and accounting never adds them. Every company picks one currency to measure itself in. IAS 21 (IFRS) and ASC 830 (US GAAP) call it the **functional currency**; other systems call it the company, local or base currency. This guide and the companion package say **base currency**. The rules are:

- A foreign-currency transaction is recorded at the rate on its date.
- At each period end, monetary items (cash, wallets, receivables, payables) are re-measured at the closing rate. The difference goes to P&L as an FX gain or loss.
- The balance sheet, the P&L and the tax return are all in that one currency. "Total assets: 1 BTC + 1 USD" cannot be compared, audited or taxed.

**The units are never thrown away.** The bank statement is in USD and the wallet shows BTC; those facts are kept as they are. Every multi-currency accounting system stores both on each journal line: Odoo has `amount_currency` + `currency_id` next to `debit`/`credit` in company currency, NetSuite has `fxamount` next to `amount`, and SAP keeps document-currency and local-currency amounts. Units are the facts. Value is a measurement that is re-done when rates move.

**Why an entry must balance in value.** Double entry's core check is debits = credits. Buying 1 BTC for 60,000 USD has 1 unit on one side and 60,000 on the other, so units can never be equal across currencies. The only way to verify that the entry is complete is to compare value in the one measuring currency: 60,000 USD of BTC in, 60,000 USD of cash out. Units are checked too, but **per currency**: the BTC lines net to zero in BTC and the USD lines net to zero in USD. That needs the trading account described below. Nothing is ever summed across currencies; units are only ever summed within their own currency.

**Crypto is an asset, not a currency, for the standards.** The IFRS Interpretations Committee (agenda decision, June 2019) concluded that holdings of cryptocurrencies are not cash and not financial assets, and fall under IAS 2 when held for sale in the ordinary course of business, otherwise IAS 38. It did not rule on functional currency, but in practice no cryptocurrency meets the IAS 21 indicators (the currency that mainly influences prices and costs), and US GAAP likewise does not treat BTC or USDT as cash or a currency. The base (functional) currency is a fact about the business and is a real currency: the local currency for most companies, possibly USD for a crypto-native one. How a holding is measured depends on what it is and why it is held:

- IFRS: a crypto asset held for use or investment is usually an intangible asset (IAS 38). Under the cost model it stays at cost less impairment (IAS 36: written down when impaired, never written up above cost). The revaluation model needs an active market and sends increases to other comprehensive income as a revaluation surplus, except to the extent an increase reverses a revaluation decrease of the same asset previously recognised in P&L, which goes to P&L (IAS 38.85); decreases reach P&L only beyond that surplus (IAS 38.86). A broker-trader holding it for sale measures it at fair value less costs to sell through P&L (IAS 2.3(b)). A stablecoin that gives a contractual right to redeem for cash can be a financial asset (IFRS 9) instead, depending on its terms.
- US GAAP: ASU 2023-08 (ASC 350-60) measures in-scope crypto assets at fair value through net income. Its scope excludes assets that give enforceable rights to underlying goods, services or other assets, which usually leaves redeemable stablecoins such as USDT outside it (assessed on their terms, often as financial assets).

Which applies is an accounting policy and a legal analysis per asset: have an accountant set it once, because it decides when and where gains appear. A ledger whose revaluation books every difference in P&L (as the companion package's does, through its exchange account) fits IAS 21 monetary items, fair value through P&L under ASU 2023-08 or for IAS 2.3(b) broker-traders, and financial assets at fair value through P&L. It does not implement the IAS 38 revaluation model (no OCI) or IAS 36 impairment: for a holding at cost, do not mark the account revaluable, and post an impairment as an ordinary base-currency entry to an accumulated impairment account, a contra asset next to the holding (it moves no units, and keeps cost and impairment apart as IAS 38.118(c) discloses them). The holding's carrying value is then its base value less its share of that contra: relieve both on disposal.

**Storage.** Each ledger has a **base currency**; the books balance in it. Every line stores two numbers next to its currency:

- `currency` and `amount`: the signed amount in **that currency's minor units** (100 USDT = 100000000);
- `base_amount`: the line's effect on the books in the base currency's minor units. For a line that brings an amount in, what it was worth when posted (equal to `amount` for a base-currency line); for a line that takes part of a holding out, the carrying value it removes (the difference to what it fetched is a realized result). On revaluation, exchange-result and rounding lines, `amount` is 0 and `base_amount` is the adjustment. An account's base balance, the sum, is its carrying value; no single line says what a holding is worth today.

Name the columns so that "amount" always means the line's own currency. A schema whose `amount` silently means the *base* value invites exactly the wrong reading ("is this USDT amount in USDT or in the base currency?"), and a `SUM(amount)` that means different things in different tables.

All of them are integers. The ledger never does decimal arithmetic. A currency registry records each currency's **scale** (USD 2, IRR 0, USDT 6) for display and exports only.

- "Smallest booked unit" is your choice, not the blockchain's. Wei (1e-18 ETH) overflows a 64-bit integer at about 9.2 ETH. Cap scale at 8 (92 billion units of headroom) and round dust off where it enters.
- Avoid `NUMERIC(36,18)` everywhere "to be safe". It does not remove rounding decisions; it hides them, and every language boundary then needs a decimal type.

**Who converts.** The application, with whatever rate source it trusts (the exchange's fill price, a central-bank rate, a price feed). It posts both amounts. The ledger stays a ledger: no rate table, no rate parsing, no rounding mode. The two amounts give the rate only approximately: the base amount is rounded, so a line of a few minor units implies a very wrong rate. For audit, record the rate and its source in the entry's metadata, keyed by currency.

**Balancing (the trading-account method).** Every entry balances in base amounts, **and** in each currency's own amounts. A conversion cannot balance per currency by itself (100 USDT in, 10,000 cents out), so it nets each currency through a **currency trading account** (the companion package calls it the **exchange account**):

| Line | Currency | Units | Value |
|---|---|---|---|
| USDT wallet | USDT | +100.000000 | +100.00 |
| Cash | USD | -100.00 | -100.00 |
| Trading | USDT | -100.000000 | -100.00 |
| Trading | USD | +100.00 | +100.00 |

The trading lines can be added automatically: the ledger sees which currencies do not net to zero and adds the netting lines. The trading account then gives you two things for free:

- its **units** per foreign currency, debit-positive as stored, with the sign reversed, are your open position in that currency (the table shows Trading USDT -100 against a +100 holding; a report of the revenue-type trading account's natural, credit-positive balance shows +100, the position itself), as long as revenue, expense and equity lines are booked in the base currency. A foreign-currency P&L line (sales credited in USDT against a USDT receivable) nets within its own entry and never reaches the trading account, yet the receivable is exposure: in general the position is the net units of the asset and liability accounts;
- its **base** balance is your FX (exchange) result, realized and unrealized together, as long as holdings leave at their carrying value and only real currencies reach it (see "Disclosing the exchange difference" below when crypto does). Make it a revenue-type "Exchange gains and losses" account and the result appears in P&L (the companion package refuses an exchange account that is not revenue or expense: the year-end close would never sweep it). The year-end close moves that value into retained earnings currency by currency; a base-currency row's units move with its value, so after a close only the foreign units still describe positions.

**Disclosing the exchange difference (IAS 21.52(a)).** This is the one home of this recipe; the package's README and architecture notes link here. The trading account's base balance is the IAS 21 figure only while every result booked there is an exchange difference of a real currency. Revaluing fair-valued crypto against it (or settling a crypto hold at a carrying value other than the hold's) books fair-value changes there too. A query by cause does not separate them for every kind of row: revaluation rows carry the revalued currency and no units, so their currency is their cause, and year-end sweep rows are tagged as such, but an exchange puts the gross base value of each leg on its own currency's row, so a per-currency slice of exchange rows mixes trade legs with results; only one entry's rows summed across currencies are a result. So, over the period's rows of the trading account:

1. leave out the year-end close's sweep rows, or a closed year nets to zero;
2. take out the revaluation rows of crypto currencies;
3. for every other entry that moves a crypto currency, take out the base sum of that entry's rows (its crypto result: zero for an exchange at carrying value).

What remains is the exchange difference. Step 3 also takes out a real-currency result declared in an entry that moves crypto (a EUR receivable paid in a stablecoin), so settle such an item in two entries through a base-currency clearing account (the EUR item out at its carrying value with its exchange result, then the crypto in), and settle a crypto hold in an entry of its own. Simpler still, keep crypto results on their own P&L line where you control the posting, and revalue crypto only where it is measured at fair value through P&L.

**Checks that keep typos out of the FX result.** The trading account absorbs whatever does not net, so the ledger MUST check the caller's own lines first:

- **Value.** The caller's lines balance in base amounts, within conversion rounding of one unit per foreign line. Otherwise "100 USDT worth $1,000" typed instead of $100 becomes a $900 FX gain.
- **Units.** Units are unbalanced in either zero currencies or at least two (an exchange). Unbalanced units in exactly one currency (100 USDT in, 90 USDT out) are an error, not an exchange.
- **Rounding.** In a currency whose units net to zero, values may differ by at most one unit per line that moves units. The caller should allocate with largest remainder.
- **Results.** An explicit realized result earns no rounding tolerance of its own and must be carried by the value gap of its currency's lines in the same entry; otherwise the rounding row would cancel it and the declared result would vanish. Where that currency's units are also exchanged in the entry, the result is merged into its trading row, so the whole entry must balance exactly.

**Realized differences at settlement.** A receivable booked at $100 for 100 USDT and settled when 100 USDT is worth $110 leaves a $10 value gap with no units moving. Record it as an explicit value-only line on the trading account: a realized FX result, never a silent absorption (IAS 21.28, ASC 830-20). The same goes for every disposal or settlement: the outgoing line removes the holding's **carrying value** (all of it, or its share under the cost formula: FIFO, weighted average, specific identification), what it fetched goes on the other side, and the difference is the realized result. For a monetary item in a real currency that result is an exchange difference and belongs on the trading account. For a non-currency asset (crypto at cost under IAS 38, crypto at fair value under ASC 350-60 or IAS 2.3(b), inventory) it is a gain or loss on disposal (IAS 38.113), not an exchange difference: book it on its own P&L line in the base currency, so the trading account's result stays an FX figure that IAS 21.52(a) can disclose. Where the same crypto goes in and out of one entry (a payable denominated in BTC paid with BTC held at a different cost), its units net to zero and the gap has no units to ride on: book it in two entries through a base-currency clearing account (the payable out against the clearing account at its carrying value, then the BTC out at its cost against the clearing account, with the gain or loss on the disposal line). Relieving at today's value instead leaves the gain on the balance sheet: until the next revaluation on a revalued account, for good on one at cost. An invariant can catch the second case: a holding with no units left must carry no value.

**Revaluation.** At period end, **monetary** foreign-currency balances (cash, wallets, receivables, payables, user balances) are brought to the closing rate with a revaluation entry: per account, currency and party, a value-only line (units 0) against the trading account. Non-monetary items (inventory, prepayments, fixed assets) stay at historical rates, so mark revaluable accounts explicitly. The application supplies the closing value; the rate stays in application code.

**Year-end and foreign units.** Closing a year moves revenue and expense **value** into retained earnings; foreign **units** on P&L accounts stay put. Unit balances of P&L accounts therefore only mean something per period (turnover), not as balances.

**Realized vs unrealized.** The trading-account method reports them together. Splitting them requires knowing the carrying value of what was settled, i.e. open-item matching (section 14.2). Build that only if your reporting framework requires the split.

---

## 5. Time and dates

### 5.1 Three clocks

| Clock | Column | Meaning |
|---|---|---|
| Event time | on the source document | When it happened (sale at 23:58). |
| Accounting date | `entries.entry_date` DATE | Which day and period the books assign it to. |
| Recorded time | `entries.created_at` | When the system wrote it. |

These differ legitimately: a late invoice, a correction in the next period, an offline device syncing tomorrow. Keep all three. Never derive the accounting date from `created_at`.

### 5.2 The accounting date is a calendar date

- Store it as `DATE`, in the **business's timezone** (a ledger attribute), computed once at posting. Comparisons on dates MUST be date-to-date (or `Y-m-d` strings), never instants: the app server, the database session and the business can all be in different zones.
- If you also store a period key (`'2026-03'`), it MUST be derived from the date by one function, and an invariant MUST check they agree. Otherwise some readers use one and some the other. Better: store the DATE and a `period_id` FK, and let a trigger verify the date falls within the period's bounds.
- Store period **bounds as dates**: inclusive start, exclusive end (`[starts_on, ends_on)`). Half-open ranges tile with no gap or overlap.

### 5.3 Non-Gregorian fiscal calendars

Keep the calendar logic in one pluggable component: `key(date)`, `bounds(key)` and `fiscalYear(key)`. The database stores Gregorian dates and the bounds the calendar computed, so it never needs to understand a non-Gregorian or 4-4-5 retail calendar.

Test the calendar with a **property test**: every day of several years falls in its own period's bounds, and consecutive periods tile. The studied system computed bounds by binary search over its key function, which is clever because bound and key can never disagree. A tiling test gives the same guarantee with simpler code.

### 5.4 Guard rails

- **Books start date**: refuse entries before it. Opening balances are posted on the start date (section 8.8).
- **Future dating cap**: refuse entries more than N days ahead. Future-dated entries are both a fat-finger and a fraud vector.

---

## 6. Immutability and corrections

### 6.1 Append-only, enforced by the database

`UPDATE` and `DELETE` on entries and lines MUST be refused by a trigger. ORM model events are a convenience, not protection: raw queries, other services and migrations bypass them. The studied system's comment says it best: *"'we never update ledger rows' holds exactly until someone writes a quick fix script at 2am, and a trigger does not have bad nights."*

### 6.2 Corrections are reversals

- A correction is a **reversing entry**: every line mirrored (same account and party, negated amount; with transfers, each row with its sides swapped), with `reverses_entry_id` pointing at the original. Then post the corrected entry fresh.
- **At most once:** a unique index on `reverses_entry_id`.
- **Never reverse a reversal:** "undo the undo" chains make the audit trail unreadable. To restore, post the correct entry again. Enforce this in the trigger and in an invariant.
- **Dating.** If the original's period is still open, date the reversal in that period, usually on the original date, so the period's figures are right. If the period is closed, date it in the current open period. A **material prior-period error** (IAS 8 / ASC 250) is corrected retrospectively: post the correction against **opening retained earnings** with a distinct posting role (`prior_period_adjustment`), not through current-period P&L, and restate comparatives in the reports.
- **Verify the mirror.** Checking only that a reversal names an original is not enough: one with a different amount or account, or pointing into another tenant, would pass. Build reversals in one server-side function from the stored original, and check the mirror property in an invariant.

### 6.3 No soft-deletes on ledger rows

A `deleted_at` column on the journal invites "hide this entry" features that silently change history. If your framework adds such columns everywhere, exclude the journal.

**Keep personal data out of journal text.** Descriptions, memos and meta are append-only, so a customer's name written into them can never be erased. Reference parties by id; render names from the party record, which can be anonymized (section 19.1).

### 6.4 Source documents freeze what they asserted

An invoice, receipt or pro-forma MUST store everything it showed **as it was at issue**: line descriptions, unit prices, tax rate and amount, seller and buyer identity (name, tax id, address). Do not keep foreign keys to mutable master data and re-render later.

The studied system did this well. Pro-formas carry a seller snapshot, and a per-line VAT record stores the rate and amount actually posted, so a refund next year reverses exactly what was charged, never the rate in force at refund time.

### 6.5 The deliberate escape hatch

Some deletes are legitimate: erasing a whole tenant on request, or dropping a test ledger. Provide **one** escape hatch with these properties:

- scoped to a transaction and to **one ledger** (`SELECT set_config('accounting.purge_ledger', '<id>', true)` in PostgreSQL);
- it allows `DELETE` and never `UPDATE`;
- at commit, every row it deleted must have left **with its whole ledger**. This check is the guarantee: without it, "delete a line" alone removes one entry from a closed period, and "delete a line, insert a different one" rewrites it. Refusing that ledger's inserts while the flag is set only makes such a misuse fail earlier.

A session setting is not access control: any SQL session can set it, and the database cannot tell a legitimate purge from an erasure by a compromised application role. The real controls are outside the flag: only the application's database role can write the accounting tables, the purge is reachable from one audited code path that logs who ran it and why, and retention law is checked first (section 19.1). Rows of your own that reference the ledger's rows (allocations, documents with an entry id) go in the same transaction, before the purge. The purge is one transaction sized by the ledger: for a very large tenant, plan it as a maintenance operation.

---

## 7. Posting: idempotency and pipelines

### 7.1 The idempotency key

Every entry carries `(ledger_id, source_type, source_id, purpose)` with a **unique constraint**:

- `source_*` names the business document that causes the entry (invoice 42, payment 9, stock move X): a payment's entry has the payment as its source, not the invoice it pays;
- `purpose` distinguishes the several entries one document may produce (`issue`, `cogs`, `reversal`, `price_adjustment`).

An event that can happen more than once for one document (several payments of an invoice, a payment made again after the first was reversed) MUST have its own source document: the key stays taken after its entry is reversed, and a second post with the same lines is a replay that writes nothing.

The unique index makes a duplicate **impossible**, not merely checked for. Retries, a backfill running beside a live hook, and two workers on the same job all converge on one row. The studied system relied on exactly this to let a boot-time backfill and live posting run over the same history safely.

### 7.2 Replay vs conflict

If the key already exists:

- **same content** (accounts, amounts, parties): this is a retry, so return the existing entry;
- **different content**: this is not a retry but a bug in the caller. Refuse loudly. Answering with the old entry would hide the bug.

Compare a **fingerprint**: a hash of the lines as written, order-insensitive (direction, account, currency, amounts, party, explicit results, the adjusting flag). Exclude cosmetic fields (description, memo, metadata), the actor and the date, so a retry after midnight, by another worker or with reworded text is still a retry. The price: a recurring event with the same lines and only a new date is a replay, so it needs the occurrence in its key (section 7.1).

### 7.3 Racing writers

Two concurrent posts of the same key: one wins the unique index; the other gets a unique violation. Catch it, roll back to a savepoint, re-read the winner and apply 7.2. Do not use "check then insert" without the unique index; that has a race window.

### 7.4 Same transaction as the document

When posting is synchronous, **post inside the transaction that saves the source document**: the invoice and its entry commit or roll back together. No orphan entry for a failed invoice, and no paid invoice without its entry.

### 7.5 Asynchronous posting (claims and outbox)

When the business operation must never wait on, or fail because of, the books (a POS selling offline, a warehouse receiving goods), post asynchronously:

- An **outbox/queue** of unposted events, filled **by the database** (an `AFTER INSERT` trigger on the event table) in the same transaction as the event. A late-committing event is then queued exactly when it becomes visible. The studied system did this for stock moves.
- A **claims** table `(ledger, source_type, source_id, role) PRIMARY KEY` plus the ids of the entries the claim produced. It marks "posted" atomically with the entries, and later undo logic knows exactly what to mirror. An empty claim means "settled, nothing to post".
- **One writer** function that every posting path goes through.
- **Visible lag and poison handling.** If failures are only logged and a permanently broken event is retried forever, the books fall behind the business with no signal to the user. Track attempts and last error per queued event, park it after N failures, and surface the backlog in the product ("books are 3 days behind: 2 sales need an account mapping").
- Treat **expected retries** (a cost changed between plan and write) as info, not error, so real errors stand out.

### 7.6 Posting rules are code, and exhaustive

Map each event kind to its posting rule in **one table or function**, keyed by an exhaustive type (`Record<EventKind, Rule>`). A new event kind is then a compile error until someone decides how it posts. The studied system did this for stock moves.

### 7.7 Missing configuration is a visible state, not a skip

If a rule needs an account the tenant has not set up (VAT payable, a platform clearing account), the posting MUST stop that event visibly. It must not post somewhere "close enough" or silently skip and continue with later events that depend on it.

---

## 8. Periods and closing

### 8.1 What closing means

Closing a period makes it read-only: no entry may be dated inside it. Closing is what lets auditors, tax filings and investors rely on last month's numbers.

Distinguish two strengths of close:

- **Soft close** (month-end): operational postings (sales, purchases, automated pipelines) are refused. Privileged **adjusting entries** (accruals, audit adjustments, the inventory count) are still allowed.
- **Hard close** (after the year-end audit or a tax filing): final, nothing posts.

Year-end work arrives weeks or months after December. With only hard, sequential, never-reopen closes, you must either keep December open until the audit ends (which blocks closing January to March) or push adjustments into the new year (which misstates both years). Common designs:

- an **adjusting period** ("period 13", dated on the last day of the fiscal year, flagged `kind = adjusting`) that stays open after month 12 is soft-closed;
- a **closing period** for the year-end closing entry;
- or soft close per month plus hard close per fiscal year.

If your tooling supports only hard close, hard-close a period only once its adjustments are done. (The companion package has both: soft close for month end, hard close when final.) Monthly hard close is optional.

### 8.2 The check must be serialized with the close

A trigger that refuses inserts into closed periods is **necessary but not sufficient** under READ COMMITTED:

```
T1 (posting, backdated to March)      T2 (closing March)
reads: March open                     
                                      sets March closed, commits
inserts entry, commits      -> entry inside a closed period
```

The trigger in T1 cannot see T2's uncommitted close. Use a **lock protocol**. Every posting takes a lock on the ledger (or period) in **shared** mode and holds it until commit. Closing takes it **exclusive**. On PostgreSQL, `pg_advisory_xact_lock_shared(hashtext(period))` in postings and the exclusive form in close is one way. Every writer must take it: a row checked only by a pre-check or a non-locking trigger can still land in a month that is being closed.

A row lock works the same way and is portable: posting does `SELECT ... FROM ledgers WHERE id = ? FOR SHARE`; closing does `FOR UPDATE`. Put the shared lock **inside the insert trigger** too, so raw writers are serialized as well.

### 8.3 Nothing behind the last close

Refusing "dates inside a closed period" is not enough if periods are created on demand. A date in a never-used month **before** the last closed period would create a fresh, open period behind the close. Refuse any entry dated before the end of the latest closed period.

### 8.4 Certify the close

At close, compute and store a **certificate**: entry count, per-account debit and credit totals, and a checksum over them. Write it under the exclusive lock, with **one** function that an invariant re-runs later to prove the closed period still says the same thing. This catches what only a bypass could do: a disabled trigger, a manual `INSERT`, a table-level restore that left tables out of step. A whole-database restore to an earlier point is consistent with itself and passes: keep your own record of what was closed and when. A database guard can also refuse a close whose certificate rows or entry count do not match the period; the checksum, computed in application code, is checked by the invariant. The studied platform ledger did this (sales, refunds, expenses, row count).

The per-account totals double as a **balance cache that can never go stale**: closed periods are immutable, so balances roll forward from them (section 13.3).

### 8.5 Readiness checks and reopening

Before close, refuse when:

- the period has not ended yet (no early close by default);
- an earlier period is still open (sequential close);
- domain prerequisites are pending: unposted events in the queue, unclosed POS days, an unfinished bank reconciliation, payouts awaiting approval.

**Reopening.** Never-reopen is the simplest rule. It has a cost: a month closed by mistake cannot be undone. If you allow reopening, record it as an explicit **event** (who, when, why), restricted to a senior role. Invalidate and re-issue the certificate, reopen every later period too (or refuse while later ones are closed), and never let it happen after a tax filing references the period. The companion package reopens only soft closes (a hard close is final) and keeps the latest soft close and reopen with their actors on the period row; the full history with the reason is the application's audit log (section 19.2), written in the same transaction as the call.

### 8.6 Late items for a closed period

There are two legitimate policies; pick one per ledger and document it:

1. **Refuse.** The caller must post in the open period with a reference to the original date. This is the cleanest for audit.
2. **Roll forward.** An automated pipeline that must never stall moves the entry to the first day of the first open period and records the original date in the description or meta. The studied system did this for warehouse and POS postings. The cost: period totals and the **tax period** differ from the business period, so tax reports must use the source document's date, not the entry date.

### 8.7 Year-end

- Revenue and expense accounts are **temporary**, and so are dividends declared and owner drawings (equity accounts that close to retained earnings or capital). Mark closing equity accounts explicitly, or post dividends and drawings straight to retained earnings (the companion package has no closing-equity flag: its close sweeps revenue and expense only). At fiscal year-end, a closing entry moves temporary balances into **retained earnings**, with `source = the fiscal year` and `role = 'year_end_close'` so it is idempotent. Record the year's status (open, closed) so the system knows which years have been closed.
- **Income statements MUST exclude the closing entry** (filter on its posting role); otherwise the annual P&L shows zero.
- Alternatively, compute earnings virtually in the balance sheet and post the closing entry only at the formal year close (section 13.5).

### 8.8 Opening balances and migration

A single lump "opening balance" entry breaks every subledger: aging, payment matching and costing fail from day one. Load instead:

- receivables and payables **per open document** (party, document number, date, due date, open amount);
- inventory **per cost layer** (item, quantity, unit cost);
- fixed assets **per asset** (cost, accumulated depreciation, remaining life);
- other balance-sheet accounts as balances;
- for a **mid-year** migration, the year-to-date P&L by account, so the first year's income statement is complete, with prior years in retained earnings.

Post them against an "opening balance equity" (suspense) account. That account must net to zero when the migration is complete, and an invariant should say so.

---

## 9. Document numbering

- **Gapless** where law or auditors require it (invoices, journal entry numbers in many jurisdictions). Allocate from a counter row **inside the transaction that uses the number**, under a row lock: one upsert that always writes the row, `INSERT ... ON CONFLICT DO UPDATE SET next = next + 1 RETURNING next` (not `DO NOTHING` then `SELECT ... FOR UPDATE`: the counter waits on the lock for two round trips instead of one). A rollback gives the number back, so there is no gap and no duplicate. Refuse deleting or rewinding a counter in the database, or a number is issued twice. All of this holds within one database: after a failover to an asynchronous replica, committed numbers can be lost and issued again. Where numbers leave the system (invoices, tax filings), commit synchronously to a standby.
- **Scope** the counter per ledger, series and fiscal year (`INV-1405-000123`). Keep one series per year: switching the prefix mid-year starts a second sequence at 1, and the year's numbering is no longer one continuous run. Change it only at a year boundary, and keep checking every series that ever numbered a document. A year still takes postings after it ends (the year-end close, audit adjustments, reversals), so fix each year's series, and whether it is numbered at all, at its first posting rather than reading the current setting: otherwise the change makes those late postings start a second series, or leave unnumbered entries in a numbered year. Serialize a year's first postings on a lock every setting shares (two processes on old and new settings during a deploy would otherwise each start the year in their own series), and start the year's entry counter at 1: never continue a counter that already numbered documents.
- Back every number with a **unique index** `(ledger_id, number)`. `max(seq)+1` under an advisory lock is not enough: any writer that skips the lock can duplicate a number undetected.
- **Assign once and store.** Numbers derived on read with `row_number()` shift whenever history changes.
- **Cost:** gapless numbering serializes all writers of one counter until commit, and no design avoids that: the next number is known only once the previous writer commits or rolls back. So number journal entries only where a rule asks for it, and decide before the first posting of a year. Keep those transactions short, scope counters narrowly (per tenant and year, not global), and do not hold the counter lock while calling external services.
- **Offline devices** (an application concern, section 18) cannot share a gapless counter. Give each device a code and a per-device sequence (`<tenant, device_code, seq>` unique) for its documents, and accept that the tenant-wide document sequence is not gapless. If the law requires a tenant-wide gapless number, assign it on the server when the document arrives.
- **Date-ordered numbering.** Most statutory rules ask for a continuous sequence in the order entries were recorded or validated, which numbers assigned at posting and never changed already give. Some chronological daily-book rules go further and want entry numbers in **date order**; numbers assigned at posting are out of date order whenever an entry is backdated. There, a common practice is a **temporary** number at posting and a **permanent**, date-ordered number assigned when the period is finalized. Check what your jurisdiction requires, and store both if it needs it.
- **Voids.** An invoice that was never delivered or transmitted may be voided: it keeps its number, gets status `void` and a reversing entry. Once an invoice has been issued (and always under e-invoicing regimes), corrections are **separate documents with their own numbers**: credit notes, sales returns, corrective invoices or cancellation submissions referencing the original. Never delete or renumber.

---

## 10. Defense in depth and invariants

### 10.1 Four layers

| Layer | Catches | Example |
|---|---|---|
| Types and validation | Malformed input | Positive integer amount, known account code |
| Service (single writer) | Business rule violations with clear errors | Group account, control account without party, closed period |
| Database constraints and triggers | Every writer, including raw SQL | Append-only, balanced at commit, same-tenant references |
| Invariant job | What the first three cannot see, plus bypasses | Payout exceeds refund, closed period changed |

Each rule SHOULD exist in the service (for a good error message) **and** in the database (for enforcement). The service check is UX; the database check is the guarantee.

### 10.2 Database constraints worth having (PostgreSQL)

Portable (any SQL database with CHECK and composite foreign keys; SQLite cannot add CHECKs to an existing table, so there the invariant checker stands in):

- **Every row balanced:** on transfers, `amount >= 0 AND base_amount >= 0 AND (amount > 0 OR base_amount > 0)`; `currency <> base_currency OR amount = base_amount`; the two sides are not the same account and party.
- **Same tenant, same date:** composite FKs `(ledger_id, debit_account_id) REFERENCES accounts(ledger_id, id)` (and for the credit side), `(entry_id, ledger_id, entry_date) REFERENCES entries(id, ledger_id, entry_date)`, `(ledger_id, base_currency) REFERENCES ledgers(id, base_currency)`. A cross-tenant row, a row dated off its entry, or a base amount in the wrong currency then cannot be stored.
- **Reversals of originals only:** `(reverses_entry_id, reversed_is_reversal) REFERENCES entries(id, is_reversal)` with `CHECK (reversed_is_reversal = false)`: a reversal of a reversal is a foreign-key violation, not a code path.
- `CHECK (transfer_count >= 1)` on entries; `CHECK` on enumerations (account type, period status, party rule, transfer kind), or a native enum.
- Unique: `(ledger_id, code)` on accounts; the idempotency key; `(ledger_id, number)`; `reverses_entry_id`.
- FKs with `ON DELETE RESTRICT` everywhere.

PostgreSQL triggers on top:

- **Complete at commit:** `CREATE CONSTRAINT TRIGGER ... AFTER INSERT ON entries DEFERRABLE INITIALLY DEFERRED` that checks `count(transfers) = transfer_count`. It must be deferred because the header is inserted before its transfers.
- **Nothing added later:** a `BEFORE INSERT` trigger on transfers refuses when the entry already has `transfer_count` rows. Rows inserted earlier in the same statement are visible to row-level `BEFORE` triggers, so bulk inserts count correctly.
- **Account rules per side:** postable, the account's fixed currency, its party rule.
- **Append-only** triggers on entries and transfers, and on the certificate rows of a closed period (a stray row in a period not yet closed may be deleted; the close replaces it); a **freeze** trigger on closed periods.
- **Immutable identity** of accounts: code, type and ledger.

Know your driver: a deferred constraint fails **at COMMIT**. Frameworks often surface that as a different exception type than statement errors (Laravel raises a bare `PDOException` from commit). Handle both.

### 10.3 Invariants: what the trial balance cannot see

Run a scheduled job (daily, plus after migrations) that checks narrow truths and **reports** each breach. It never "fixes" the books; a human posts the correction. Generic ones:

1. Every entry has its declared number of rows, and every row is well-formed.
2. Each ledger's lines sum to zero, in base amounts and in every currency.
3. Lines agree with their entry (ledger, date) and their account (same ledger, postable, party where required).
4. Every entry's date lies within its period, and period rows agree with the calendar. (A write into a closed period is caught exactly by the certificate check in 6. With out-of-order closes allowed (`sequential_close` off), an open period can sit before a closed one, and a bypass write into it breaks rule 8.3 without touching any certificate: nothing reports it, and closing that period later certifies it. Keep sequential closing on where bypass writes are possible. Comparing `created_at` with `closed_at` instead would trust two application servers' clocks.)
5. Every reversal mirrors its original, and no reversal is itself reversed.
6. Closed periods still match their certificate.
7. Numbering counters agree with the number of numbered entries (gapless).

Domain invariants carry the real value. Examples from the studied platform:

- each paid order's sale entries **reconstruct the order total** (catches a dropped or duplicated line);
- every refunded line has **one** refund entry **for its price**;
- no payout exceeds the refund it settles, per line and overall;
- refunds payable is never negative;
- cash account = Σ sales − Σ payouts ± manual vouchers (counted explicitly, so an owner draw cannot silence the check);
- the AR control balance per customer equals that customer's open invoices.

Write each invariant as a **separate** check with a stable name. Make one failing check never hide the others, and alert on any breach.

---

## 11. Multi-tenancy

- A **ledger** is one set of books (tenant, company, branch). **Every** table carries `ledger_id`, or hangs off a row that does (this package's certificate rows hang off a period and its balance-lock rows off an account), and **every** unique key includes it.
- **Every** query filters by it. A lookup by primary key alone ("find the entry this reverses") MUST also check the ledger, or a crafted id reaches into another tenant.
- Cross-tenant references MUST be impossible at the database: same-ledger checks in triggers, or composite FKs.
- **Tests:** for every new accounting surface, a test proves tenant A never sees, references or affects tenant B's rows.
- Per-tenant **serialization** of closes against postings (postings share one lock per ledger, a close takes it exclusively) is usually fine and simplifies reasoning. Do not use one global lock for everything.
- Ownership transfer between users or organizations moves the **namespace** of permanent rows and nothing else. The studied system allowed exactly that through a transaction-scoped session flag checked by its permanence trigger.

---

## 12. Concurrency

- Use **READ COMMITTED plus explicit locks** (row or advisory) for the few places that need serialization: closing versus posting, numbering, per-ledger valuation updates. SERIALIZABLE is an alternative, but every caller must then retry on serialization failure.
- **Lock order:** always take locks in the same order to avoid deadlocks (the companion package's full order is in its ARCHITECTURE.md, "Lock order"). A transaction that posts and then closes in the same ledger upgrades a shared lock, so avoid doing both in one transaction.
- **Advisory lock keys:** `hashtext()` is 32 bits, so collisions are possible. A collision only adds waiting, never incorrectness, but use the two-int form `(class, key)` to namespace lock kinds.
- **Batch bulk imports.** A posting holds its ledger lock and number counter until it commits. One transaction that imports a year of history makes a waiting close, and every posting queued behind that close, wait for the whole import: commit in batches.
- **Plan outside, verify inside.** Heavy computation (planning many entries) can run before taking the lock, as long as everything it relied on is re-verified inside the locked transaction: the claim is still free, the cost is still the same. The studied pipeline threw a `StalePrice` error and re-planned on the next pass.
- **One posting pass per tenant at a time.** If an in-process guard ensures that, every other entry point (a cron catch-up, for example) must go through the same guard. Where one bypasses it, database locks may still prevent double posting, but the guard is no longer a guarantee.
- **Retries that re-fetch a live rate** produce different values, so the retry becomes an idempotency conflict, not a replay. Fix the rate on the source document when it is created and convert from that.
- **Isolation level matters for idempotency.** "Catch the unique violation, then re-read the winner" only works under READ COMMITTED. Under REPEATABLE READ (a caller's outer transaction, or MySQL's default), the re-read uses the old snapshot and cannot see the winner, so the caller must retry the whole transaction.
- **Deadlocks between multi-period transactions.** A transaction that posts into several periods takes several counter and period locks. Pre-create period rows outside posting transactions (a monthly job), take locks in one fixed order, and retry the transaction on deadlock (SQLSTATE `40P01`).
- **Balances that must not go negative** (user wallets, prepaid credit): two withdrawals that each check "balance >= amount" and then write can both pass. Serialize them per balance, not per account: one tiny lock row per (account, currency, party), written in sorted order with an upsert that always updates it (`INSERT ... ON CONFLICT DO UPDATE SET version = version + 1`; `DO NOTHING` takes no lock on a row that already exists, so the two withdrawals would not wait for each other), then check the derived balance **after** writing, before commit. No stored balance is needed, so nothing can drift. Use the limit for balances owned by one party, not for a busy shared account: every posting would wait on one lock, and each check re-sums more rows. Two users never wait for each other on these locks (a gapless counter still serializes all writers of its scope). Apply the limit to ordinary postings only: a **reversal may go below zero**. A deposit charged back after the user spent it really did leave them owing; the books must say so, and the invariant job lists every such balance for a human to settle.
- **Holds** (a withdrawal waiting for approval or a chain confirmation) are ordinary entries, not a pending state outside the books: move the amount from "user balance" to "withdrawals pending" when requested, then out of "pending" when sent, or back when cancelled. Keep each hold apart on "pending" (its party the withdrawal, not the user): with foreign currencies, a revaluation then re-measures each hold on its own, and each leaves at exactly its own value instead of a share of a pool that someone has to work out. Do not reverse hold entries: cancel by moving the amount back, and record a payout that failed after it was sent as its own entry, then hold again under a new document. The limit above makes over-holding impossible, and giving "sent" and "cancelled" one shared idempotency key makes the two outcomes mutually exclusive in the database.
- Test races with **two real database sessions** and a short `lock_timeout`, asserting that the second session blocks (SQLSTATE `55P03`). Unit tests with mocks cannot show this.

---

## 13. Reporting and balances

### 13.1 Derive, do not store mutable balances

A stored running balance is a cache that every writer must remember to update, in the same transaction, under contention, forever. Derive balances with `SUM` over indexed lines. If you need speed, roll forward from immutable checkpoints (13.3).

### 13.2 One statement, one snapshot

A trial balance computed as two queries (Σ debits, then Σ credits) can straddle a commit and show an imbalance that never existed. Compute it in **one** statement, or in a REPEATABLE READ transaction.

### 13.3 Roll forward from closed periods

balance(account, as of D) = Σ certified totals of closed periods ending on or before D + Σ lines dated after the last such period and up to D.

This is exact because closed periods are immutable and nothing can be dated behind the last close (section 8.3). It requires sequential closing: with out-of-order closes, an open earlier period breaks the assumption, so fall back to a full scan.

### 13.4 Statements and pagination

- Account and party statements: opening balance = balance as of the day before `from`; then lines ordered by `(entry_date, entry_id)` with a running balance, one row per entry by default (with the counter-accounts read from the entry) and every line on request.
- Paginate with a **keyset cursor** on that ordering, never by offset. A page's running balance starts from the opening balance plus everything before the cursor, computed by query, not by summing earlier pages client-side. The companion package streams oldest first in date windows; a UI that pages newest first builds its own keyset query over the signed view.
- Stream large exports. If an export has a row ceiling, **fail** when the ceiling is exceeded rather than truncating silently. The studied system failed, which is the right default.

### 13.5 Standard reports

- **Trial balance**: per-account net, rendered in debit and credit columns.
- **Income statement**: revenue and expense accounts over a date range.
- **Balance sheet**: assets, liabilities and equity as of a date, plus the earnings not yet closed into retained earnings. Retained earnings shown = posted retained earnings + Σ(revenue − expense) of all **prior** years not yet closed. **Current-year earnings** = Σ(revenue − expense) since the fiscal year start. Without these lines the balance sheet does not balance. Read both from the revenue and expense **balances** as of the balance-sheet date (they include the closing entry, so they are zero for a year already closed), never from an income statement that leaves the closing entry out: after the close that adds the year's result a second time.
- **Aging**: open items per party by due date. Store `due_on` on the invoice or entry; aging is a query, not a stored bucket.
- Every report states its **basis** (accounting date vs recorded time) and its **as-of instant**.

---

## 14. Accruals, open items and other subledgers

### 14.1 Accrual basis and revenue recognition

Keep the books on an **accrual** basis: revenue is recognized when it is earned, and expenses when they are incurred, not when cash moves. For SaaS this is the most important rule in this section.

- **Subscriptions billed in advance:** the invoice credits **deferred revenue** (a contract liability), not sales. A recognition schedule then moves one slice per period from deferred revenue to revenue. Each run posts with the key `(contract, 'recognize', period_key)`, so it is idempotent and a re-run cannot double-recognize. Recognizing sales on payment instead is a simplification: make that choice explicitly and revisit it before revenue matters to investors or tax.
- **Prepaid expenses** (annual hosting paid up front) mirror this: an asset released to expense by schedule.
- **Accrued expenses** (a bill not yet received for a service already used) post at period end and **auto-reverse** on day one of the next period, with posting role `accrual` and `accrual_reversal`.
- **Stored value** (gift cards, wallet credit, loyalty points) is a liability until redeemed. Unredeemed balances (breakage) need a written policy and their own posting role.

### 14.2 Open items: receivables and payables

A party dimension (section 3.3) gives each party's **balance**, not their **open invoices**. Aging, partial payments, overpayments, credit notes and "which invoice did this payment settle?" need an **allocation** table: `(payment entry, invoice entry, party, amount, date)`. Key it on entries (or documents), never on a transfer id: a line is the sides of an entry summed per account, party and currency (section 2.1). It is append-only, and corrections are reversing allocations. An invoice's open amount = its amount − Σ allocations. An invariant checks that Σ open items per party = the party's control-account balance.

### 14.3 Manual journals: approval, evidence, duties

Automated postings come from documents. Manual journals are where both errors and fraud concentrate.

- **Draft state outside the journal.** A manual entry is a draft (its own table) until approved. Only approval posts it.
- **Maker-checker.** The approver is not the preparer, with amount thresholds that need a second approver. Record both people on the entry.
- **Reason and evidence are mandatory.** Attach the supporting documents (hash-stored, append-only) and link them to the entry.
- **Restricted accounts.** Some accounts (cash, bank, retained earnings, control accounts) should refuse manual lines entirely, or require a senior approver.

### 14.4 Other subledgers worth modelling properly

- **Cheques** (common for large payments in some markets): post-dated cheques received and issued have a lifecycle (received → deposited → cleared or bounced) with their own accounts (notes receivable or payable, cheques in collection). Model the cheque as a document with a state machine; each transition posts an idempotent entry.
- **Fixed assets:** an asset register with cost, useful life and method, and depreciation posted per period with the key `(asset, 'depreciation', period_key)`. Disposals post the gain or loss.
- **Intercompany:** when one owner has several ledgers, intercompany entries post paired due-to and due-from lines sharing one key. An invariant checks the pairs match, and consolidation eliminates them.

### 14.5 Auditor support

Provide a read-only auditor role, a standard export of the journal and master data (SAF-T-like: accounts, parties, entries, lines, documents), and the audit trail of who prepared, approved, closed and exported what.

---

## 15. Inventory valuation and COGS

Inventory is a subledger with quantities. Its value MUST reconcile with the inventory GL accounts.

- **Valuation method:** FIFO or weighted average for fungible goods. **Specific identification** is required (IAS 2.23) for items that are not ordinarily interchangeable and for goods or services produced and segregated for specific projects, and is inappropriate for interchangeable items (IAS 2.24). For fungible stock such as bulk raw materials, letting a user pick which batch was consumed lets them choose the cost of sales, which is a known manipulation route. Pick one method per item class, document it, and never switch silently.
- **Lower of cost and net realizable value:** write inventory down when its NRV falls below cost (spoilage, obsolescence), as a separate entry with its own role.
- **Valuation layer table:** per batch, store the cost per unit the books carry, the quantity still held, and quantities moved out to each destination (COGS, waste, staff meals, count variance). Update it **in the same transaction** as the entries that move value.
- **Late prices:** goods received without a price post at an **estimate**. When the real price arrives, post a **true-up**, (actual − estimate) × quantity, to every place the value went (inventory still held, COGS already consumed, waste, products made from it). Never edit the original entries.
- **Price corrections hit the right counter-account.** A supplier price correction belongs against **payables or GRNI** (goods received not invoiced), not against the cash or bank account that paid the original receipt. Posted against the account the receipt credited, a correction to a purchase paid at receipt changes a bank account's book balance without any bank movement, and bank reconciliation breaks.
- **Costing must be date-effective** if the method says so. A signature that promises date-effective cost must deliver it or be removed.
- **Rebuilds must be deterministic** and reproduce what incremental processing produced, or record that they did not. A rebuild that re-derives "lateness" from today's data can produce different layer values than history did. Run rebuild-vs-incremental comparisons in tests.
- **Reconcile:** an invariant that Σ(layer quantity × cost) equals the inventory GL balance within an explicit, posted rounding tolerance.

---

## 16. Tax and e-invoicing

- **Store the tax as posted:** per document line, the rate, the taxable base and the tax amount, frozen at posting. Refunds and voids use those stored values, never today's rate.
- **Per line or per invoice, consistently.** Tax law often specifies which. Compute at that level and allocate any residue with largest-remainder.
- **Refunds return exactly what was charged.** For partial refunds use a **cumulative** method: tax refunded so far = round(tax × refunded share so far), and each refund posts the difference. Many partial refunds then sum exactly to the original tax.
- **Tax-inclusive vs tax-exclusive** pricing is a per-line attribute stored with the line, not a global setting read at posting time.
- **Tax period vs accounting period:** if late items roll forward (section 8.6), tax reports must select by the source document's tax date.
- **E-invoicing / fiscal submission** to a tax authority is a **state machine with persisted, immutable submission records**: `draft → submitted(attempt, request id, payload hash) → accepted(reference) | rejected(errors) → submitted(next attempt) ...`. Keep the invoice's own number and date as the business reference, and give each transmission attempt its own idempotency key (the invoice id plus an attempt number): some authorities require a unique transmission or file name and expect a rejected invoice to be sent again, with the same number and date, under a new one, while others derive the reference from the invoice itself, so a retry of one attempt must reuse its key and a resubmission must not. Corrections and cancellations of an accepted invoice are new submissions that reference the original.

  Generating an upload file and logging the export suits a manual-upload workflow, but it cannot prove what was filed.
- The **invoice number sent to the authority** is part of the frozen document and is never re-derived from data that can change.
- **VAT control accounts and settlement.** Keep output VAT and input VAT in separate accounts, and split input VAT into recoverable and non-recoverable (non-recoverable input VAT is capitalized into the cost of what was bought). At each tax period end, a **settlement entry** moves both into VAT payable or receivable. Store a **tax code and taxable base on each line**, so the return is a query that reconciles to the GL.

---

## 17. Bank reconciliation

- **Model:** a reconciliation `(account, statement_date, statement_balance)` and the journal lines ticked as cleared in it, each identified by its entry, account, party and currency (never by a transfer id). Both are append-only.
- **Enforce:** a ticked line belongs to the reconciled account; a line is ticked in at most one reconciliation; Σ cleared lines + previous reconciled balance = statement balance.
- Lines once reconciled are already immutable (section 6). Reversing a reconciled bank line is correct only if the bank also reversed the movement (a bounced cheque, for example). For a booking error where the money really moved (the wrong expense account), **reclassify** instead: post a new entry that moves the amount between the two non-bank accounts and leaves the bank line alone. Warn, or require a reason, when someone reverses a reconciled bank line.
- Bank feeds: import statement lines into a separate table and **match** them to journal lines. Never post directly from a feed without a rule and a review step.

---

## 18. Offline clients and sync: keep them out of the ledger

The accounting module SHOULD know nothing about devices, clocks, sync envelopes or conflict resolution. That complexity belongs to the application's sync layer. Mixing it into the ledger couples the most correctness-critical code to the most change-prone code.

- **Clients send source documents** (a sale, a stock count, an expense) through the sync layer. The **server** turns documents into entries, through the one posting API. Posting rules then live in one place.
- **Idempotency bridges the two.** The document's id (minted on the client) is the entry's source key, so a re-synced document cannot post twice.
- **Validate at the boundary.** Do not trust device-computed totals (expected cash, day totals) or device clocks. Recompute from the documents, and take the accounting date from the business day the user chose, bounded by server rules.
- **Device-local document numbering** (section 9) is an application concern too. The ledger's own entry numbers are assigned on the server.

---

## 19. Retention, erasure, audit and testing

### 19.1 Retention vs the right to erasure

Most jurisdictions require books to be kept for 5 to 10 years. Erasure requests about personal data usually mean **anonymizing parties** (names, phone numbers and emails on the party records), not deleting the ledger. That is only possible if journal text never contained the personal data in the first place (section 6.3). Deleting an entire tenant's ledger is a business decision with legal sign-off, done through the single purge path (section 6.5) and logged.

### 19.2 Audit log

- Every privileged action (manual entry, reversal, period close or reopen, chart change, export) writes an audit row **in the same transaction** as the action.
- The audit log is **append-only** (trigger) and MUST NOT cascade-delete with the user who acted. Use `ON DELETE SET NULL` plus a denormalized actor name, or never hard-delete actors.
- The list of audit action names is a checked-in vocabulary, with a test that every writer uses a known action. The studied system had this.

### 19.3 Testing

- **Run tests against the production database engine.** In building this package, PostgreSQL rejected a migration that SQLite accepted (a self-referencing FK emitted before the primary key), and SQLite compared `'2026-03-10'` unequal to `'2026-03-10 00:00:00'` where PostgreSQL's `date` type coerced both. Each engine hides different bugs, so run the suite on both.
- **Do not wrap tests in a transaction** if you test deferred constraints. They only fire at a real COMMIT.
- **Property tests** for calendars (tiling), allocation (parts sum to whole), and posting (any generated balanced draft posts; any unbalanced one is refused).
- **Concurrency tests** with two real sessions (section 12).
- **Cross-tenant tests** for every surface (section 11).
- **Run the invariant suite after each test** that writes to the books. It is a cheap, generic oracle.
- **Unit-test posting rules as pure functions** (event in, planned lines out), separate from the writer. The studied pipeline's planners were pure, which made them testable without a database.

---

## 20. Lessons from the studied system

### Patterns worth copying

| Pattern | Why it works |
|---|---|
| Append-only journal enforced by triggers | Survives bugs, old releases and humans |
| Reversal-once partial unique index | Makes a double correction impossible |
| Unique `(source, role)` idempotency key + replay-mismatch check | Backfills and live posting coexist; caller bugs surface |
| Shared/exclusive lock between posting and close | Closes the READ COMMITTED race on closed periods |
| Certified close statement + recomputing invariant | Detects bypasses after the fact |
| Narrow domain invariants (payout ≤ refund, lines reconstruct order total) | Catch balanced-but-wrong books |
| Codes as account ids; chart seeded from one list with a drift test | Readable dumps, stable meaning |
| Exhaustive direction function, exhaustive posting rule map | New cases fail loudly |
| Per-line tax record frozen at posting | Refunds reverse exactly what was charged |
| Frozen document snapshots (seller, lines, totals) | Re-printing shows what was issued |
| Claims table recording which entries each source produced | Exact undo and mirror, idempotent async posting |
| DB-trigger-fed posting queue | No lost events, even when commits arrive late |
| Pure planners, single writer | Testable rules, one choke point for guards |
| One transaction-scoped purge flag | Erasure possible without weakening permanence |
| Exports fail rather than truncate | No silently partial data |

### The widely cited StackOverflow model

Two StackOverflow threads are often used as a blueprint: [Relational Data Model for Double-Entry Accounting](https://stackoverflow.com/questions/59432964) (accepted answer by PerformanceDBA, 2019) and its follow-up [Report from Double Entry Accounting](https://stackoverflow.com/questions/59521817). The model covers a small "House" (a community bank, cooperative or casino) with a General Ledger plus one external Account per customer:

- `LedgerTransaction (LedgerNo = credit leg, LedgerNo_Dr = debit leg, Amount)` for internal moves;
- `AccountTransaction (LedgerNo, XactTypeCode Cr/Dr, XactTypeCode_Ext, AccountNo, Amount)`, where the Cr/Dr code applies to the ledger leg and the customer account takes the other side;
- monthly `AccountStatement` and weekly `LedgerStatement` rows with stored closing balances;
- all writes through stored procedures.

**Worth taking:**

- **One business transaction is one atomic article.** The answer's argument against "two independent rows that must both exist" is sound. This guide's entry of balanced transfers keeps that atomicity (one transaction, a header that counts its rows) while allowing compound entries.
- **Validate before the verb, and write only through one API.** This guide's single writer (section 7).
- **Stable, meaningful ledger numbers** and **posting only to leaf accounts** (section 3).
- **Stored statements are published figures.** A statement sent to a customer, or a closed month, is audited, so what it said must be kept. That is this guide's period certificate (section 8.4).
- **Month end is a back-end batch job,** never a button in the UI. A "batch" table is acceptable only as job utility (restart points, parallelism), never as accounting data.

**Where it falls short:**

- **Compound events do not fit one pair.** Withdrawal plus fee becomes several separate business transactions, and so does any sale with tax or discount. Nothing ties them together atomically.
- **Credit or debit is decided by a list of transaction types** (`IN ('AC','Dp')`). A new type silently counts as a debit. Derive the side from the Cr/Dr code instead.
- **Statements cut by timestamp, with no lock.** Rows are stamped with the transaction's *start* time (`NOW()` in PostgreSQL, `GETDATE()` at statement start elsewhere). A transaction that starts before the cut-off and commits after the statement was computed is missing from that statement. It is also excluded from every later total, which only counts rows after the cut-off, so it is lost. Stored balances are safe only with a close lock (section 8.2) and nothing writable behind the close (section 8.3).
- **Classification slips.** The example ledger labels `HouseCash` a liability. Cash the business holds is an asset; what it owes customers is the customer accounts.
- **Out of scope for the answer, but needed in production:** idempotency keys for external events (a retried payment callback must not credit twice), append-only enforcement, period locks, tenancy, and a representation of currency exchange (rows that merely carry a currency cannot express a conversion; section 4.5).
- **Porting the procedures to PostgreSQL has traps:**
  - `COMMIT` is illegal inside a PL/pgSQL block that has an `EXCEPTION` handler;
  - an explicitly opened cursor is closed by `COMMIT` (only `FOR`-loop cursors survive);
  - `SELECT ... INTO` without `ORDER BY ... LIMIT 1` takes an arbitrary row, for example an arbitrary old statement as the opening balance;
  - procedures are not `SECURITY DEFINER` by default, so with "only SELECT granted" the procedures themselves cannot write;
  - `BEFORE INSERT OR UPDATE` validation triggers allow updates. Append-only needs triggers that refuse `UPDATE` and `DELETE`.
- The thread's second answer (two rows per transaction, `REAL` amounts) stores money as floating point: do not use it.

---

## 21. Checklist

**Model**
- [ ] Entries of balanced transfers (or header + signed lines), integer amounts in minor units; base currency on the ledger; `currency` + `amount` + `base_amount` on each row (section 4.5)
- [ ] One way to write: lines that say "up" or "down"; the ledger decides debit or credit
- [ ] Accounting date (`DATE`) and recorded time stored separately; period FK with `[start, end)` bounds
- [ ] Party dimension per side; control accounts require it
- [ ] Group vs postable accounts; code, type and ledger immutable; archive instead of delete

**Integrity**
- [ ] Every row balanced by CHECK; entry complete at commit; nothing added later
- [ ] Append-only triggers on entries, transfers and certificates; closed periods frozen
- [ ] Same-ledger composite FKs for transfers, accounts, periods and reversals
- [ ] Unique: idempotency key, `(ledger, number)`, `reverses_entry_id`, `(ledger, code)`

**Behaviour**
- [ ] Single writer; post in the source document's transaction (or claims + DB-fed outbox)
- [ ] Replay returns the existing entry; a different payload is refused
- [ ] Corrections are mirrored reversals, dated in an open period, at most once, never chained
- [ ] Posting/close lock protocol; nothing dated behind the last close
- [ ] Close: ended, sequential, prerequisites met, certificate written
- [ ] Gapless numbering where a rule requires it: in-transaction, with a unique index

**Operations**
- [ ] Invariant job with generic and domain checks; alert on breach; never auto-fix
- [ ] Posting backlog and failures visible to users and operators
- [ ] Audit log append-only, in-transaction, not cascade-deleted
- [ ] Retention policy written; erasure = anonymize parties; purge path audited

**Tests**
- [ ] Suite runs on the production DB engine; deferred constraints tested at real commit
- [ ] Concurrency (two sessions), cross-tenant, property and invariant-after-each-test
