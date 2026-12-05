# Destructive test probes — safety interlock

The reset/load/security probes and four browser audit launchers intentionally reset a disposable database. They now refuse to run unless the effective Laravel configuration is local/testing, uses a loopback MySQL connection and one of the dedicated database names amial_conc, amial_test or amial_testing, has no database URL or read/write override, and the invoking process explicitly sets AMIAL_ALLOW_DESTRUCTIVE_TESTS=1.

Example (isolated development host only):

```sh
APP_ENV=testing DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=amial_conc AMIAL_ALLOW_DESTRUCTIVE_TESTS=1 php scripts/pentest.php
```

Use the same opt-in for the corresponding shell wrappers. Never set this flag in Coolify or on production, reuse production credentials, point loopback at a production tunnel, or use a shared data store. Keep production secrets and network access out of test environments. The interlock is not a substitute for database privileges and environment isolation. It does not alter normal application requests, production migration commands or recovery scripts. Other operational tools need their own review.
