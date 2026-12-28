# Tests

**ADVARSEL:** Testene tømmer pluginets tabeller. Brug kun en WordPress, der må smides væk, aldrig hjemmesiden.

Kræver PHP, Node med Playwright og en lokal WordPress med pluginet aktivt og brugeren `admin`/`admin`
(kan ændres med `VEP_TEST_USER` og `VEP_TEST_PASS`).

```
export VEP_TEST_WP_ROOT=/sti/til/wordpress
export VEP_TEST_URL=http://localhost:8099
export VEP_TEST_ALLOW_RESET=1

php tests/php/run.php            # database, vindere, mails og migration
node tests/e2e/run.js            # skærme og formularer i browser
node tests/e2e/run.js "winner"   # kun tests med "winner" i navnet
```

De to kommandoer deler database og skal køres efter hinanden.
