<?php

namespace DbSimple;

/**
 * DbSimple_Generic: universal database connected by DSN.
 * (C) Dk Lab, http://en.dklab.ru
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 * See http://www.gnu.org/copyleft/lesser.html
 *
 * Use static DbSimple_Generic::connect($dsn) call if you don't know
 * database type and parameters, but have its DSN.
 *
 * Additional keys can be added by appending a URI query string to the
 * end of the DSN.
 *
 * The format of the supplied DSN is in its fullest form:
 *   phptype(dbsyntax)://username:password@protocol+hostspec/database?option=8&another=true
 *
 * Most variations are allowed:
 *   phptype://username:password@protocol+hostspec:110//usr/db_file.db?mode=0644
 *   phptype://username:password@hostspec/database_name
 *   phptype://username:password@hostspec
 *   phptype://username@hostspec
 *   phptype://hostspec/database
 *   phptype://hostspec
 *   phptype(dbsyntax)
 *   phptype
 *
 * Parsing code is partially grabbed from PEAR DB class,
 * initial author: Tomas V.V.Cox <cox@idecnet.com>.
 *
 * Contains 3 classes:
 * - DbSimple_Generic: database factory class
 * - DbSimple_Generic_Database: common database methods
 * - DbSimple_Generic_Blob: common BLOB support
 * - DbSimple_Generic_LastError: error reporting and tracking
 *
 * Special result-set fields:
 * - ARRAY_KEY* ("*" means "anything")
 * - PARENT_KEY
 *
 * Transforms:
 * - GET_ATTRIBUTES
 * - CALC_TOTAL
 * - GET_TOTAL
 * - UNIQ_KEY
 *
 * Query attributes:
 * - BLOB_OBJ
 * - CACHE
 *
 * @author Dmitry Koterov, http://forum.dklab.ru/users/DmitryKoterov/
 * @author Konstantin Zhinko, http://forum.dklab.ru/users/KonstantinGinkoTit/
 *
 * @version 2.x $Id$
 */
/**
 * Use this constant as placeholder value to skip optional SQL block [...].
 */
if (!defined('DBSIMPLE_SKIP')) {
    define('DBSIMPLE_SKIP', log(0));
}

/**
 * Names of special columns in result-set which is used
 * as array key (or karent key in forest-based resultsets) in
 * resulting hash.
 */
if (!defined('DBSIMPLE_ARRAY_KEY')) {
    define('DBSIMPLE_ARRAY_KEY', 'ARRAY_KEY');   // hash-based resultset support
}
if (!defined('DBSIMPLE_PARENT_KEY')) {
    define('DBSIMPLE_PARENT_KEY', 'PARENT_KEY'); // forrest-based resultset support
}

/**
 * DbSimple factory.
 */
class Generic {

    /**
     * Map of DSN schemes to adapter class names (lower case).
     * Allows legacy/alternative scheme names to work with existing adapters.
     *
     * @var array<string,string>
     */
    private static $adapterAliases = array(
        'mysql'    => 'mysqli',
        'mariadb'  => 'mysqli',
        'sqlite'   => 'litepdo',
        'sqlite3'  => 'litepdo',
    );

    /**
     * DbSimple_Generic connect(mixed $dsn)
     *
     * Universal static function to connect ANY database using DSN syntax.
     * Choose database driver according to DSN. Return new instance
     * of this driver.
     *
     * You can connect to MySQL by socket using this new syntax (like PDO DSN):
     * $dsn = 'mysqli:unix_socket=/cloudsql/app:instance;user=root;pass=;dbname=testdb';
     * $dsn = 'mypdo:unix_socket=/cloudsql/app:instance;charset=utf8;user=testuser;pass=mypassword;dbname=testdb';
     *
     * Connection by host also can be made with this syntax.
     * Or you can use old syntax:
     * $dsn = 'mysql://testuser:mypassword@127.0.0.1/testdb';
     *
     * @param string|array $dsn
     * @return Database|null
     * @throws \InvalidArgumentException When the DSN scheme has no known adapter.
     */
    public static function connect($dsn) {
        // Load database driver and create its instance.
        $parsed = self::parseDSN($dsn);
        if (!$parsed || empty($parsed['scheme'])) {
            return null;
        }

        $class = self::getAdapterClass($parsed['scheme']);
        if (!class_exists($class)) {
            throw new \InvalidArgumentException(
                "Unknown database driver: " . $parsed['scheme'] . "."
            );
        }

        $object = new $class($parsed);

        $prefix = isset($parsed['ident_prefix']) ? $parsed['ident_prefix']
            : (isset($parsed['prefix']) ? $parsed['prefix'] : null);
        if ($prefix !== null && $prefix !== '') {
            $object->setIdentPrefix($prefix);
        }

        $dsnForCache = isset($parsed['dsn']) ? $parsed['dsn'] : $parsed;
        $object->setCachePrefix(md5(serialize($dsnForCache)));

        return $object;
    }

    /**
     * Returns the fully qualified adapter class name for a DSN scheme.
     *
     * @param string $scheme
     * @return string
     */
    public static function getAdapterClass($scheme) {
        $scheme = strtolower((string)$scheme);
        if (isset(self::$adapterAliases[$scheme])) {
            $scheme = self::$adapterAliases[$scheme];
        }
        return '\\DbSimple\\Adapter\\' . ucfirst($scheme);
    }

    /**
     * Parse a data source name.
     * See parse_url() for details.
     *
     * @param string|array $dsn
     * @return array|null
     */
    public static function parseDSN($dsn) {
        if (is_array($dsn)) {
            if (!isset($dsn['dsn'])) {
                $dsn['dsn'] = $dsn;
            }
            return $dsn;
        }

        if (!is_string($dsn) || trim($dsn) === '') {
            return null;
        }
        $dsn = trim($dsn);

        $parsed = parse_url($dsn);
        if ($parsed === false || empty($parsed['scheme'])) {
            // parse_url() fails on DSNs like "litepdo:///var/lib/db.sqlite"
            $parsed = self::parseDsnManual($dsn);
        }
        if (!$parsed || empty($parsed['scheme'])) {
            return null;
        }

        $parsed['scheme'] = strtolower($parsed['scheme']);

        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $params);
            $parsed += $params;
        }

        $path = isset($parsed['path']) ? $parsed['path'] : null;
        if (empty($parsed['host']) && empty($parsed['socket'])
            && is_string($path) && strpos($path, '=') !== false
        ) {
            // Parse as PDO DSN string, e.g. "mysql:unix_socket=...;dbname=...".
            $parsedPdo = self::parseDsnPdo($path);
            if ($parsedPdo) {
                unset($parsed['path']);
                $parsed = array_merge($parsed, $parsedPdo);
            }
        }

        $parsed['dsn'] = $dsn;
        return $parsed;
    }

    /**
     * Minimal fallback parser for DSNs which parse_url() cannot handle
     * (for example "driver:///absolute/path").
     *
     * @param string $dsn
     * @return array|null
     */
    private static function parseDsnManual($dsn) {
        if (!preg_match('~^([A-Za-z][A-Za-z0-9+.\-]*):(.*)$~s', $dsn, $m)) {
            return null;
        }

        $result = array('scheme' => strtolower($m[1]));
        $rest = $m[2];

        if (strncmp($rest, '//', 2) === 0) {
            $rest = (string)substr($rest, 2);
            $slashPos = strpos($rest, '/');
            $authority = $slashPos === false ? $rest : substr($rest, 0, $slashPos);
            $rest = $slashPos === false ? '' : substr($rest, $slashPos);

            $atPos = strrpos($authority, '@');
            if ($atPos !== false) {
                $userInfo = substr($authority, 0, $atPos);
                $authority = substr($authority, $atPos + 1);
                $colonPos = strpos($userInfo, ':');
                if ($colonPos === false) {
                    $result['user'] = $userInfo;
                } else {
                    $result['user'] = substr($userInfo, 0, $colonPos);
                    $result['pass'] = substr($userInfo, $colonPos + 1);
                }
            }

            if ($authority !== '') {
                if (preg_match('~^(\[[^\]]+\]|[^:]*)(?::([0-9]+))?$~', $authority, $h)) {
                    if ($h[1] !== '') {
                        $result['host'] = $h[1];
                    }
                    if (!empty($h[2])) {
                        $result['port'] = (int)$h[2];
                    }
                } else {
                    $result['host'] = $authority;
                }
            }
        }

        $queryPos = strpos($rest, '?');
        if ($queryPos !== false) {
            parse_str(substr($rest, $queryPos + 1), $params);
            $result += $params;
            $rest = substr($rest, 0, $queryPos);
        }

        if ($rest !== '') {
            $result['path'] = $rest;
        }

        return $result;
    }

    /**
     * Parse string as DBO DSN string.
     *
     * @param string $str
     * @return array
     */
    public static function parseDsnPdo($str) {
        if (!is_string($str) || $str === '') {
            return array();
        }

        if (strncmp($str, 'mysql:', 6) === 0) {
            $str = substr($str, 6);
        }

        $arr = explode(';', $str);

        $result = array();
        foreach ($arr as $v) {
            $v = explode('=', $v, 2);
            if (count($v) == 2 && $v[0] !== '') {
                $result[$v[0]] = $v[1];
            }
        }

        if (isset($result['unix_socket'])) {
            $result['socket'] = $result['unix_socket'];
            unset($result['unix_socket']);
        }

        if (isset($result['dbname'])) {
            $result['path'] = $result['dbname'];
            unset($result['dbname']);
        } elseif (isset($result['file'])) {
            $result['path'] = $result['file'];
            unset($result['file']);
        }

        if (isset($result['charset'])) {
            $result['enc'] = $result['charset'];
            unset($result['charset']);
        }

        return $result;
    }

}
