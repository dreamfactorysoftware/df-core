## DreamFactory Core

[![Total Downloads](https://poser.pugx.org/dreamfactory/df-core/d/total.svg)](https://packagist.org/packages/dreamfactory/df-core)
[![Latest Stable Version](https://poser.pugx.org/dreamfactory/df-core/v/stable.svg)](https://packagist.org/packages/dreamfactory/df-core)
[![Latest Unstable Version](https://poser.pugx.org/dreamfactory/df-core/v/unstable.svg)](https://packagist.org/packages/dreamfactory/df-core)
[![License](https://poser.pugx.org/dreamfactory/df-core/license.svg)](http://www.apache.org/licenses/LICENSE-2.0)

> **Note:** This repository contains the core code of the DreamFactory platform. If you want the full DreamFactory platform, visit the main [DreamFactory repository](https://github.com/dreamfactorysoftware/dreamfactory).

## Overview

DreamFactory is a secure, self-hosted enterprise data access platform that provides governed API access to any data source, connecting enterprise applications and on-prem LLMs with role-based access and identity passthrough.

## Documentation

Documentation for the platform can be found on the [DreamFactory wiki](http://wiki.dreamfactory.com).

## Installation

> **Note:** This document is currently intended for developers who desire to add DreamFactory to an existing Laravel project. 
For more information, see the [full platform repository](https://github.com/dreamfactorysoftware/dreamfactory).


Edit your project’s composer.json to require the following package.

	“require”:{
		"dreamfactory/df-core": "~0.21.1"
	}

Save your composer.json and do a "composer update" to install the package.
Once the package is installed edit your config/app.php file to add the LaravelServiceProvider in the Providers array.

	‘providers’ => [
		….,
		….,
		'DreamFactory\Core\LaravelServiceProvider'
	]

Next run "php artisan vendor:publish" to publish the config file df.php to config/ directory and a helpful test_rest.html file to public/ directory.

If you have setup your database connection right in your .env file then run the following migration.
	
	php artisan migrate

Now if you have setup the phpunit config right in phpunit.xml (Use the supplied phpunit.xml-dist file in the package to use the right params) file then you should be able to run the unit tests.

	phpunit vendor/dreamfactory/df-core/tests/

## Turning off all scripting

`DF_SCRIPTING_DISABLE` turns off script engines (see df-script). With `DF_SCRIPTING_DISABLE=all` (or `true`, `1`, `yes`, `on`) it also turns off
service settings that start a program, load native code or use files chosen in a service configuration. Packages
check these with `DreamFactory\Core\Utility\ScriptingSetting`, which reads the setting the same way df-script does.
Such a setting is refused with a 503 and a message that names it, when the configuration is saved and when the
service runs. With the setting unset, or naming only some engines, these settings work as before. The setting is
read from the configuration (`df.scripting.disable` from df-script, or `df.scripting_disable` from df-core), so after
a change run `php artisan config:clear` (or `config:cache` again) and restart PHP-FPM and queue workers.

In df-core, the database of a SQLite service must then be a name without a folder, or a path inside the SQLite
storage folder (`DF_SQLITE_STORAGE`, by default `storage/databases`). The system database is not affected.

`ScriptingSetting` also has the shared checks that packages use for connection strings: ODBC drivers must be the
installed driver or a name registered with the ODBC driver manager, ODBC and PostgreSQL connection values may not
contain the characters that separate settings in those connection strings, configured URLs must use http or https,
and cURL options that use files, sockets or engines of the instance, set the URL or protocols, or take a callback are
not available.

## The address of the server for itself

`DreamFactory\Core\Utility\OwnAddress` lets the server call itself, for example to try the rules every day (df-system). It tries
`DF_INTERNAL_URL`, `MCP_INTERNAL_BASE_URL`, `http://127.0.0.1` and `APP_URL`, and uses the first at which this server answers. Set
`DF_INTERNAL_URL` (for example `http://web`) where none of the others leads to it.

## Status codes for refused calls

`DF_ACCESS_STATUS_CODES` chooses the status codes of calls that are refused for who sent them or for what they may do:

| Call | `classic` (default) | `standard` |
| --- | --- | --- |
| No key and no session | 400 | 401 |
| Key that is not valid (unknown, replaced, deleted), or without a role | 400 | 401 |
| The same key, together with the session of a person | 403 | 401 for a key that is not valid, 403 without a role |
| Session that has expired or is not valid | 401 | 401 |
| Session that was signed out | 403 | 401 |
| Wrong password with HTTP Basic | 500 | 401 |
| Signed in, but no key | 400 | 403 |
| Signed in, but no role for the app | 403 | 403 |
| The role of the key does not cover the call | 401 | 403 |
| The role of the person does not cover the call | 403 | 403 |
| Key or role switched off | 403 | 403 |

The messages are the same with both, and so are all other codes: 400 for a mistake in the call, 404, 409, 429 and the
answers to signing in. With `standard`, a 401 has the header `WWW-Authenticate: Bearer realm="DreamFactory"`, with
`error="invalid_token"` when a session token was sent that no longer counts. Clients that decide by the status code
should be checked before the setting is changed.

The setting is read from the configuration (`df.access_status_codes`), so after a change in `.env` run
`php artisan config:clear` (or `config:cache` again) and restart PHP-FPM. With df-system, administrators can change it
at runtime with `PATCH /api/v2/system/server_setting/access_status_codes` and `{"value": "standard"}`; `DELETE` goes back
to `.env`. `GET /api/v2/system/environment` tells administrators which one is active (`platform.access_status_codes`).

## Feedback and Contributions

* Feedback is welcome in the form of pull requests and/or issues.
* Contributions should generally follow the strategy outlined in ["Contributing to a project"](https://help.github.com/articles/fork-a-repo#contributing-to-a-project)
* All pull requests must be in a ["git flow"](https://github.com/nvie/gitflow) feature branch based on our develop branch and formatted as [PSR-2 compliant](http://www.php-fig.org/psr/psr-2/) to be considered.

### License

The DreamFactory core is open-sourced software available for use under the [Apache Version 2.0 license](http://www.apache.org/licenses/LICENSE-2.0).
