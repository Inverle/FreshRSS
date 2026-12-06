# Running tests

FreshRSS is tested with [PHPUnit](https://phpunit.de/), [PHPStan](https://phpstan.org/), [PHP\_CodeSniffer](https://github.com/PHPCSStandards/PHP_CodeSniffer/), and more.
No code should be merged in `edge` if the tests don’t pass.

## Locally

As a developer, you can run the test suite on your PC easily with `make` commands. You can run the test suite with:

```sh
cd ./FreshRSS/
make test-all
```

Some syntax, formatting, whitespace, and i18n conventions can be fixed automatically with:

```sh
make fix-all
```

Some tests can run inside some Docker images, in particular to test against minimum and maximum versions of PHP:

```sh
# Prepare
make composer-test
docker build --pull --tag freshrss/freshrss:oldest -f Docker/Dockerfile-Oldest .
docker build --pull --tag freshrss/freshrss:newest -f Docker/Dockerfile-Newest .

# Run
docker run --rm -e FRESHRSS_ENV=development -e TZ=UTC -v $(pwd):/var/www/FreshRSS freshrss/freshrss:oldest bin/composer test
docker run --rm -e FRESHRSS_ENV=development -e TZ=UTC -v $(pwd):/var/www/FreshRSS freshrss/freshrss:newest bin/composer test
```

## Integration tests

The integration tests in [`tests/integration/`](https://github.com/FreshRSS/FreshRSS/tree/edge/tests/integration) run FreshRSS like in production:
they install FreshRSS in a new temporary data directory (never your `./data/`), call the CLI scripts in sub-processes,
refresh feeds served over HTTP from the [test fixtures](https://github.com/FreshRSS/FreshRSS/tree/edge/tests/fixtures),
and send HTTP requests to FreshRSS (Web interface and APIs) served by the PHP built-in Web server.
They are not part of `make test` / `composer test`, as they are slower (about 15 seconds) and may need a database server:

```sh
make test-integration	# SQLite
make test-integration DB=pgsql	# PostgreSQL, in a temporary Docker container
make test-integration DB=mysql	# MariaDB, in a temporary Docker container
```

Without Docker, they need PHP with the extensions `curl`, `pdo_sqlite` (and `pdo_pgsql` or `pdo_mysql`), `zip`,
and an empty database with the user `freshrss`, password `freshrss`, database `freshrss` on `127.0.0.1` for PostgreSQL or MySQL/MariaDB:

```sh
vendor/bin/phpunit --testsuite integration
vendor/bin/phpunit --testsuite integration --filter FeedRefreshTest	# A single test class
FRESHRSS_INTEGRATION_DB=pgsql FRESHRSS_INTEGRATION_DB_HOST=localhost vendor/bin/phpunit --testsuite integration
```

Environment variables:

* `FRESHRSS_INTEGRATION_DB`: `sqlite` (default), `pgsql`, or `mysql`
* `FRESHRSS_INTEGRATION_DB_HOST`, `FRESHRSS_INTEGRATION_DB_USER`, `FRESHRSS_INTEGRATION_DB_PASSWORD`, `FRESHRSS_INTEGRATION_DB_BASE`: the database server
(default `127.0.0.1`, `freshrss`, `freshrss`, `freshrss`); each test class uses its own table prefix, and deletes its users at the end
* `FRESHRSS_INTEGRATION_KEEP=1`: keep the temporary directory of each test class (data, logs of the Web servers) for debugging
* `FRESHRSS_INTEGRATION_COVERAGE=<directory>`: save the code coverage of the CLI scripts and Web servers (requires [pcov](https://github.com/krakjoe/pcov))

### Writing integration tests

A test class extends `IntegrationTestCase`, which prepares a new FreshRSS instance for the class with an administrator `admin`:

* `self::cli('create-user.php', ['user' => 'alice', 'no-default-feeds' => true])` runs a CLI script (`self::cliOk()` also checks its exit code and output);
* `self::$fixturesUrl` is the address of the fixtures (`tests/fixtures/`, see its `README.md` for the URL parameters simulating HTTP errors, delays, redirections);
* `self::fixtureFile('opml/basic.opml')` gives a local copy of a fixture in which `http://fixtures.invalid` is replaced by the address of the fixtures;
* `self::query('alice', 'SELECT * FROM {entry}')` queries the database of a user (the table names are in braces);
* set `protected static bool $webServer = true;` to also serve FreshRSS at `self::$freshrssUrl`, and use `IntegrationHttpClient` to send requests with cookies.

Tests that find a bug call `self::skipIfKnownBug($condition, 'Description')` so that they are skipped until the bug is fixed.

### Code coverage

```sh
mkdir -p /tmp/coverage/integration
FRESHRSS_INTEGRATION_COVERAGE=/tmp/coverage/integration vendor/bin/phpunit --testsuite integration
php tests/integration/coverage-report.php /tmp/coverage/integration --html=/tmp/coverage/html

# Combined with the unit tests
php -d pcov.enabled=1 -d pcov.directory=. vendor/bin/phpunit --testsuite default \
	--coverage-php /tmp/coverage/unit.cov --coverage-filter app --coverage-filter lib --coverage-filter cli --coverage-filter p
php tests/integration/coverage-report.php /tmp/coverage/integration /tmp/coverage/unit.cov
```

## GitHub Actions for Continuous Integration

Tests are automatically run when you open a pull request on GitHub.
They are performed with [GitHub Actions](https://github.com/FreshRSS/FreshRSS/actions).
This ensures your code will not introduce some kind of regression. We will not merge a PR if tests fail so we will ask you to fix any bugs before reviewing your code.

If you are interested, you can take a look at [the configuration file](https://github.com/FreshRSS/FreshRSS/blob/edge/.github/workflows/tests.yml),
and the one of the [integration tests](https://github.com/FreshRSS/FreshRSS/blob/edge/.github/workflows/integration-tests.yml).

## Using feed snapshots

As feed data is volatile, it’s better to work with snapshots when debugging some issues.
Check the [description to retrieve a snapshot](06_Reporting_Bugs.md#how-to-provide-feed-data).

To serve those snapshots, you can use a mock server.
Here we will demonstrate how to work with [WireMock](https://wiremock.org/) but other solutions exist.
Here are the steps to start using the WireMock mock server:

1. Go to the mock server home folder.
If you do not have one, you need to create one.
1. Inside the mock server home folder, create the ___file_ and _mappings_ folders.
1. Copy or move your snapshots in the ___file_ folder.
1. Create the _feed.json_ file in the _mappings_ folder with the following content:
	```js
	{
		"request": {
			"method": "GET",
			"urlPathPattern": "/.*"
		},
		"response": {
			"status": 200,
			"bodyFileName": "{{ '{{' }}request.pathSegments.[0]}}",
			"transformers": ["response-template"],
			"headers": {
				"Content-Type": "application/rss+xml"
			}
		}
	}
	```
1. Launch the containerized server with the following command:
	```sh
	# <PORT> is the port used on the host to communicate with the server
	# <NETWORK> is the name of the docker network used (by default, it’s freshrss-network)
	docker run -it --rm -p <PORT>:8080 --name wiremock --network <NETWORK> -v $PWD:/home/wiremock wiremock/wiremock:latest-alpine --local-response-templating
	```
1. You can access the `<RSS>` mock file directly:
   * from the host by sending a GET request to `http://localhost:<PORT>/<RSS>`,
   * from any container connected on the same network by sending a GET request to `http://wiremock:8080/<RSS>`.
