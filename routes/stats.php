<?php

/*
|--------------------------------------------------------------------------
| Request statistics
|--------------------------------------------------------------------------
|
| Loopback request a web server without early response completion (IIS php-cgi, Apache mod_php) sends to itself to
| move recorded requests into the database outside of a client's request. No middleware: the handler checks the
| header's HMAC and does nothing else.
|
*/

Route::post('_internal/stats/tick', [\DreamFactory\Core\Statistics\Tick::class, 'handle']);
