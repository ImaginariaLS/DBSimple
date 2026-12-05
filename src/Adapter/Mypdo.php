<?php

namespace DbSimple\Adapter;

use DbSimple\Database;
use DbSimple\AdapterInterface;
use DbSimple\DatabaseInterface;
use Exception;
use PDO;
use PDOException;

/**
 * DbSimple_Mypdo: PDO MySQL database.
 * (C) Dk Lab, http://en.dklab.ru
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 * See http://www.gnu.org/copyleft/lesser.html
 *
 * Placeholders are emulated because of logging purposes.
 *
 * @author Ivan Borzenkov, http://forum.dklab.ru/users/Ivan1986/
 *
 * @version 2.x $Id$
 */

/**
 * Database class for MySQL.
 */
class Mypdo extends Database implements AdapterInterface, DatabaseInterface {

    const DEFAULT_SQL_MODE = 'STRICT_TRANS_TABLES,STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,TRADITIONAL,NO_ENGINE_SUBSTITUTION';

    /** @var PDO|null */
    private $link = null;

    public function __construct($dsn) {
        $this->_dsnParsed = $dsn;
        if (!class_exists('PDO')) {
            $this->_failConnection("-1", "PDO extension is not loaded", "PDO");
            return;
        }

        $connectionString = isset($dsn['path']) ? (string)$dsn['path'] : '';
        $base = preg_replace('{^/}s', '', $connectionString);
        $user = isset($dsn['user']) ? $dsn['user'] : 'root';
        $pass = isset($dsn['pass']) ? $dsn['pass'] : '';
        $charset = !empty($dsn['enc']) ? $dsn['enc'] : 'utf8';

        try {
            $options = array(
                PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT,
                PDO::ATTR_PERSISTENT => isset($dsn['persist']) && $dsn['persist'],
                PDO::ATTR_TIMEOUT => !empty($dsn['timeout']) ? (int)$dsn['timeout'] : 0,
            );

            if (!empty($dsn['socket'])) {
                // Socket connection
                $dsnPdo = 'mysql:unix_socket=' . $dsn['socket'] . ';dbname=' . $base;
                $dsnPdo .= ';charset=' . $charset;
                $this->link = new PDO($dsnPdo, $user, $pass, $options);
            } else if (!empty($dsn['host'])) {
                // Host connection
                $dsnPdo = 'mysql:host=' . $dsn['host']
                    . (empty($dsn['port']) ? '' : ';port=' . (int)$dsn['port'])
                    . ';dbname=' . $base;
                $dsnPdo .= ';charset=' . $charset;
                $this->link = new PDO($dsnPdo, $user, $pass, $options);
            } else {
                throw new Exception("Could not find hostname nor socket in DSN string");
            }
        } catch (PDOException $e) {
            $this->link = null;
            $this->_failConnection($e->getCode(), $e->getMessage(), 'new PDO');
            return;
        } catch (Exception $e) {
            $this->link = null;
            $this->_failConnection(-1, $e->getMessage(), 'new PDO');
            return;
        }

        $this->_applySqlMode($dsn);
    }

    /**
     * Applies sql_mode to the current session only.
     * The previous revision used SET GLOBAL, which required SUPER privilege
     * and did not affect the current connection.
     *
     * @param array $dsn
     */
    private function _applySqlMode($dsn) {
        if (!$this->link) {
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
            @$this->link->query($sql);
        } catch (\Throwable $e) {
            // Non-fatal: the server may restrict sql_mode changes.
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performGetPlaceholderIgnoreRe() {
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
    protected function _performEscape($s, $isIdent = false) {
        if (!$isIdent) {
            if (!$this->link) {
                return "'" . str_replace("'", "''", (string)$s) . "'";
            }
            return $this->link->quote((string)$s);
        } else {
            return "`" . str_replace('`', '``', (string)$s) . "`";
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performTransaction($parameters = null) {
        if (!$this->link) {
            return $this->_noConnection('START TRANSACTION');
        }
        try {
            return $this->link->beginTransaction();
        } catch (\Throwable $e) {
            return $this->_setLastError($e->getCode(), $e->getMessage(), 'START TRANSACTION');
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performCommit() {
        if (!$this->link) {
            return $this->_noConnection('COMMIT');
        }
        try {
            return $this->link->commit();
        } catch (\Throwable $e) {
            return $this->_setLastError($e->getCode(), $e->getMessage(), 'COMMIT');
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performRollback() {
        if (!$this->link) {
            return $this->_noConnection('ROLLBACK');
        }
        try {
            return $this->link->rollBack();
        } catch (\Throwable $e) {
            return $this->_setLastError($e->getCode(), $e->getMessage(), 'ROLLBACK');
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performQuery($queryMain) {
        $this->_lastQuery = $queryMain;
        if (!$this->link) {
            return $this->_noConnection($queryMain[0] ?? 'query');
        }
        $this->_expandPlaceholders($queryMain, false);
        try {
            $p = $this->link->query($queryMain[0]);
        } catch (\Throwable $e) {
            return $this->_setLastError($e->getCode(), $e->getMessage(), $queryMain[0]);
        }
        if (!$p) {
            return $this->_setDbError($p, $queryMain[0]);
        }
        if ($p->errorCode() != 0) {
            return $this->_setDbError($p, $queryMain[0]);
        }
        if (preg_match('/^\s* INSERT \s+/six', $queryMain[0])) {
            return $this->link->lastInsertId();
        }
        if ($p->columnCount() == 0) {
            return $p->rowCount();
        }
        //Если у нас в запросе есть хотя-бы одна колонка - это по любому будет select
        $p->setFetchMode(PDO::FETCH_ASSOC);
        $res = $p->fetchAll();
        $p->closeCursor();
        return $res;
    }

    /**
     * {@inheritdoc}
     */
    protected function _performTransformQuery(&$queryMain, $how) {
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
     * @param \PDOStatement|false|null $obj
     * @param string $q
     * @return false
     */
    protected function _setDbError($obj, $q) {
        $info = $obj ? $obj->errorInfo() : ($this->link ? $this->link->errorInfo() : null);
        $code = is_array($info) && isset($info[1]) ? $info[1] : -1;
        $message = is_array($info) && isset($info[2]) ? $info[2] : 'PDO error';
        return $this->_setLastError($code, $message, $q);
    }

    /**
     * {@inheritdoc}
     */
    protected function _performNewBlob($id = null) {

    }

    /**
     * {@inheritdoc}
     */
    protected function _performGetBlobFieldNames($result) {
        return array();
    }

    /**
     * {@inheritdoc}
     */
    protected function _performFetch($result) {
        return $result;
    }

}
