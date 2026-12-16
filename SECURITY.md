# Security policy

## Reporting a vulnerability

Please report it privately, not in a public issue or pull request: open [a private security advisory](https://github.com/jd1378/laravel-accounting/security/advisories/new) ("Report a vulnerability" on the repository's Security tab).

Include, as far as you can:

- the package version, Laravel version, database and its version;
- what an attacker needs (a normal user's input, application code, or database access) and what they gain;
- steps or a failing test that show it.

Do not include real ledger data, names or credentials. You will get an answer in the advisory, and credit in it if you want. Please give a fix time to be released before you publish details.

## Supported versions

Security fixes go into the latest 1.x release.

| Version | Supported |
|---|---|
| 1.x | yes |

## What counts

For a package that records money, wrong books are a security problem. Please report privately anything that lets someone:

- read or write another ledger's data through the package;
- take a `never_negative` balance below zero with ordinary postings, or end a hold twice;
- post an unbalanced or incomplete entry, or write into a hard-closed period;
- change or delete posted rows on PostgreSQL with the application role described in [ARCHITECTURE.md, "Production database setup"](docs/ARCHITECTURE.md#production-database-setup);
- inject SQL, or make `accounting:verify` pass over books it should report.

These are known and documented, so a normal issue is fine:

- A role that owns the tables, or a superuser, can disable the triggers. Use the two-role setup.
- SQLite, MySQL and MariaDB have no triggers: raw SQL there can change rows, and `accounting:verify` finds many such changes but not all ("Driver support" and "Known limits" in ARCHITECTURE.md).
- The package does not decide who may post, reverse, close or purge, or which user may see which ledger. Your application must.

When in doubt, report it privately.
