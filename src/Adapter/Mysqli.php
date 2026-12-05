<?php

namespace DbSimple\Adapter;

use DbSimple\Database;
use DbSimple\AdapterInterface;
use DbSimple\DatabaseInterface;

/**
 * DbSimple_Mysql: MySQL database.
 * (C) Dk Lab, http://en.dklab.ru
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 * See http://www.gnu.org/copyleft/lesser.html
 *
 * Placeholders end blobs are emulated.
 *
 * @author Dmitry Koterov, http://forum.dklab.ru/users/DmitryKoterov/
 * @author Konstantin Zhinko, http://forum.dklab.ru/users/KonstantinGinkoTit/
 *
 * @version 2.x $Id: Mysqli.php 247 2008-08-18 21:17:08Z dk $
 */

/**
 * Database class for MySQL.
 */
class Mysqli extends Database implements AdapterInterface, DatabaseInterface
{
    /**
     * SQL mode applied to the session by default.
     * Can be overridden or disabled with DSN parameter "sql_mode"
     * (use sql_mode=off to keep the server default).
     */
    const DEFAULT_SQL_MODE = 'STRICT_TRANS_TABLES,STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,TRADITIONAL,NO_ENGINE_SUBSTITUTION';

    /** @var \mysqli|null */
    public $link = null;

    /**
     * constructor(string $dsn)
     * Connect to MySQL server.
     */
    public function __construct($dsn)
    {
        $this->_dsnParsed = $dsn;
        if (!extension_loaded('mysqli')) {
            $this->_failConnection('-1', 'MySQLi extension is not loaded', 'mysqli_connect');
            return;
        }

        $host = isset($dsn['host']) ? $dsn['host'] : null;
        if (!empty($dsn['persist']) && $host !== null && $host !== '') {
            $host = 'p:' . $host;
        }

        $user = (isset($dsn['user']) && $dsn['user'] !== '') ? $dsn['user'] : 'root';
        $pass = isset($dsn['pass']) ? $dsn['pass'] : '';
        $db = isset($dsn['path']) ? preg_replace('{^/}s', '', $dsn['path']) : '';
        $port = !empty($dsn['port']) ? (int)$dsn['port'] : null;

        try {
            if (!empty($dsn['socket'])) {
                // Socket connection
                $this->link = @mysqli_connect(null, $user, $pass, $db, null, $dsn['socket']);
            } elseif ($host !== null && $host !== '') {
                // Host connection
                $this->link = @mysqli_connect($host, $user, $pass, $db, $port);
            } else {
                $this->_failConnection('-1', 'Could not find hostname nor socket in DSN string', 'mysqli_connect');
                return;
            }
        } catch (\Throwable $e) {
            // PHP >= 8.1 throws in the default MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT mode.
            $this->link = null;
            $this->_failConnection($e->getCode(), $e->getMessage(), 'mysqli_connect');
            return;
        }

        if (!$this->link instanceof \mysqli) {
            $this->_setDbError('mysqli_connect()');
            $this->_captureConnectionError();
            return;
        }
        $this->_resetLastError();

        $charset = !empty($dsn['enc']) ? $dsn['enc'] : 'UTF8';
        try {
            mysqli_set_charset($this->link, $charset);
        } catch (\Throwable $e) {
            $this->_setLastError($e->getCode(), $e->getMessage(), 'mysqli_set_charset()');
        }

        $this->_applySqlMode($dsn);
    }

    /**
     * Applies sql_mode to the current session only.
     * SET GLOBAL (used by the previous revision) required SUPER privilege and
     * did not affect the current connection at all.
     *
     * @param array $dsn
     */
    private function _applySqlMode($dsn)
    {
        if (!$this->link instanceof \mysqli) {
            return;
        }
        if (array_key_exists('sql_mode', $dsn)) {
            $mode = $dsn['sql_mode'];
            if ($mode === null || $mode === false || $mode === '' || $mode === '0' || strtolower((string)$mode) === 'off') {
                return;
            }
        } else {
            $mode = self::DEFAULT_SQL_MODE;
        }

        $sql = "SET SESSION sql_mode='" . str_replace("'", "''", (string)$mode) . "'";
        try {
            @mysqli_query($this->link, $sql);
        } catch (\Throwable $e) {
            // Non-fatal: the server may restrict sql_mode changes.
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performEscape($s, $isIdent = false)
    {
        if (!$isIdent) {
            // No live connection (connect failed): escape without the server.
            if (!$this->link instanceof \mysqli) {
                return "'" . str_replace(array('\\', "'"), array('\\\\', "\\'"), (string)$s) . "'";
            }
            return "'" . mysqli_real_escape_string($this->link, (string)$s) . "'";
        } else {
            return "`" . str_replace('`', '``', (string)$s) . "`";
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performNewBlob($id = null)
    {
        return new MysqliBlob($this, $id);
    }

    /**
     * {@inheritdoc}
     */
    protected function _performGetBlobFieldNames($result)
    {
        $allFields = mysqli_fetch_fields($result);
        $blobFields = array();
        $blobTypes = array(
            MYSQLI_TYPE_TINY_BLOB,
            MYSQLI_TYPE_MEDIUM_BLOB,
            MYSQLI_TYPE_LONG_BLOB,
            MYSQLI_TYPE_BLOB,
        );

        if (!empty($allFields)) {
            foreach ($allFields as $field) {
                // PHP 8.2: mysqli_fetch_fields() returns objects, not arrays.
                if (in_array((int)$field->type, $blobTypes, true)) {
                    $blobFields[] = (string)$field->name;
                }
            }
        }
        return $blobFields;
    }

    /**
     * {@inheritdoc}
     */
    protected function _performGetPlaceholderIgnoreRe()
    {
        return '
            "   (?> [^"\\\\]+|\\\\"|\\\\)*    "   |
            \'  (?> [^\'\\\\]+|\\\\\'|\\\\)* \'   |
            `   (?> [^`]+ | ``)*              `   |   # backticks
            /\* .*?                          \*/      # comments
        ';
    }

    /**
     * {@inheritdoc}
     */
    protected function _performTransaction($parameters = null)
    {
        if (!$this->link instanceof \mysqli) {
            return $this->_noConnection('START TRANSACTION');
        }
        try {
            return mysqli_begin_transaction($this->link);
        } catch (\Throwable $e) {
            return $this->_setLastError($e->getCode(), $e->getMessage(), 'START TRANSACTION');
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performCommit()
    {
        if (!$this->link instanceof \mysqli) {
            return $this->_noConnection('COMMIT');
        }
        try {
            return mysqli_commit($this->link);
        } catch (\Throwable $e) {
            return $this->_setLastError($e->getCode(), $e->getMessage(), 'COMMIT');
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performRollback()
    {
        if (!$this->link instanceof \mysqli) {
            return $this->_noConnection('ROLLBACK');
        }
        try {
            return mysqli_rollback($this->link);
        } catch (\Throwable $e) {
            return $this->_setLastError($e->getCode(), $e->getMessage(), 'ROLLBACK');
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performTransformQuery(&$queryMain, $how)
    {
        // If we also need to calculate total number of found rows...
        switch ($how) {
            // Prepare total calculation (if possible)
            case 'CALC_TOTAL':
                $m = null;
                if (preg_match('/^(\s* SELECT)(.*)/six', $queryMain[0], $m)) {
                    $queryMain[0] = $m[1] . ' SQL_CALC_FOUND_ROWS' . $m[2];
                }
                return true;

            // Perform total calculation.
            case 'GET_TOTAL':
                // Built-in calculation available?
                $queryMain = array('SELECT FOUND_ROWS()');
                return true;
        }

        return false;
    }

    /**
     * {@inheritdoc}
     */
    protected function _performQuery($queryMain)
    {
        $this->_lastQuery = $queryMain;
        if (!$this->link instanceof \mysqli) {
            return $this->_noConnection($queryMain[0] ?? 'query');
        }
        $this->_expandPlaceholders($queryMain, false);
        try {
            $result = mysqli_query($this->link, $queryMain[0]);
        } catch (\Throwable $e) {
            return $this->_setLastError($e->getCode(), $e->getMessage(), $queryMain[0]);
        }
        if ($result === false) {
            return $this->_setDbError($queryMain[0]);
        }
        if (!is_object($result)) {
            if (preg_match('/^\s* INSERT \s+/six', $queryMain[0])) {
                // INSERT queries return generated ID.
                return mysqli_insert_id($this->link);
            }
            // Non-SELECT queries return number of affected rows, SELECT - resource.
            return mysqli_affected_rows($this->link);
        }
        return $result;
    }

    /**
     * {@inheritdoc}
     */
    protected function _performFetch($result)
    {
        try {
            $row = mysqli_fetch_assoc($result);
        } catch (\Throwable $e) {
            return $this->_setLastError($e->getCode(), $e->getMessage(), $this->_lastQuery);
        }
        if ($row === false || $row === null) {
            if ($this->link instanceof \mysqli && mysqli_errno($this->link)) {
                return $this->_setDbError($this->_lastQuery);
            }
            return null;
        }
        return $row;
    }

    /**
     * @param string|array $query
     * @param \Throwable|null $exception
     * @return false
     */
    protected function _setDbError($query, $exception = null)
    {
        if ($exception instanceof \Throwable) {
            return $this->_setLastError($exception->getCode(), $exception->getMessage(), $query);
        }
        if ($this->link instanceof \mysqli) {
            return $this->_setLastError(mysqli_errno($this->link), mysqli_error($this->link), $query);
        } else {
            return $this->_setLastError(mysqli_connect_errno(), mysqli_connect_error(), $query);
        }
    }

}
