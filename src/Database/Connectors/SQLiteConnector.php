<?php

namespace DreamFactory\Core\Database\Connectors;

use DreamFactory\Core\Utility\ScriptingSetting;

class SQLiteConnector extends \Illuminate\Database\Connectors\SQLiteConnector
{
    /**
     * Establish a database connection.
     *
     * @param  array  $config
     * @return \PDO
     */
    public function connect(array $config): \PDO
    {
        $options = $this->getOptions($config);

        // SQLite supports "in-memory" databases that only last as long as the owning
        // connection does. These are useful for tests or for short lifetime store
        // querying. In-memory databases may only have a single open connection.
        if ($config['database'] == ':memory:') {
            return $this->createConnection('sqlite::memory:', $config, $options);
        }

        // Connections of database services are named "service.<service name>".
        if (str_starts_with((string)($config['name'] ?? ''), 'service.')) {
            static::checkLocation($config['database']);
        }

        // PDO driver will automatically create the file if permissions are granted.
        $file = static::databaseFile($config['database']);
        if (false === $path = realpath($file)) {
            $storage = dirname($file);
            if (false === $path = realpath($storage)) {
                // Attempt
                @mkdir($storage);
            }
            if (false === $path = realpath($storage)) {
                logger('Failed to access storage path ' . $storage);
                throw new \InvalidArgumentException('Failed to create storage location for SQLite database.');
            }
            $path = rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($file);
        }

        return $this->createConnection("sqlite:{$path}", $config, $options);
    }

    /**
     * File of a database as given in a connection: a name without a folder is a file in the SQLite storage folder
     * (df.db.sqlite_storage), anything else is used as it is.
     *
     * @param string $database
     *
     * @return string
     */
    public static function databaseFile($database)
    {
        $file = (string)$database;
        if (false === strpos($file, DIRECTORY_SEPARATOR)) {
            // no directories involved, store it where we want to store it
            if (!empty($storage = config('df.db.sqlite_storage'))) {
                $file = rtrim($storage, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $file;
            }
        }

        return $file;
    }

    /**
     * Whether a database, as given in a connection, is ':memory:' or a file inside the SQLite storage folder.
     * Links are followed.
     *
     * @param string $database
     *
     * @return bool
     */
    public static function isInStorage($database)
    {
        $database = (string)$database;
        if (':memory:' === $database) {
            return true;
        }
        if (false === strpos($database, DIRECTORY_SEPARATOR)) {
            // a name without a folder always lands in the storage folder
            return true;
        }
        $storage = (string)config('df.db.sqlite_storage');
        if ('' === $storage || null === ($storage = static::resolvePath($storage))) {
            return false;
        }
        $file = static::resolvePath($database);

        return (null !== $file) && str_starts_with($file, rtrim($storage, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }

    /**
     * Refuses a database file outside the SQLite storage folder while all scripting is disabled for this instance.
     *
     * @param string $database As given in a connection
     *
     * @throws \DreamFactory\Core\Exceptions\ServiceUnavailableException
     */
    public static function checkLocation($database)
    {
        if (ScriptingSetting::allDisabled() && !static::isInStorage($database)) {
            ScriptingSetting::check(
                'A SQLite database outside the SQLite storage folder',
                'Use a database name without a folder.'
            );
        }
    }

    /**
     * Absolute path with links followed, for a path whose last parts may not exist yet; null for a path that cannot
     * be resolved, e.g. one with "." or ".." in a part that does not exist.
     *
     * @param string $path
     *
     * @return string|null
     */
    protected static function resolvePath($path)
    {
        $missing = [];
        while (false === ($real = realpath($path))) {
            $name = basename($path);
            $parent = dirname($path);
            if ('' === $name || '.' === $name || '..' === $name || $parent === $path) {
                return null;
            }
            array_unshift($missing, $name);
            $path = $parent;
        }

        return empty($missing) ? $real : rtrim($real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $missing);
    }
}
