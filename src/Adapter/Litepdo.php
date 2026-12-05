<?php

namespace DbSimple\Adapter;

use DbSimple\Database;
use DbSimple\AdapterInterface;
use DbSimple\DatabaseInterface;
use PDO;
use PDOException;

/**
 * DbSimple_Litepdo: PDO SQLite database.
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
 * Database class for SQLite.
 */
class Litepdo extends Database implements AdapterInterface, DatabaseInterface {

    /** @var PDO|null */
    private $link = null;

    public function __construct($dsn) {
        $this->_dsnParsed = $dsn;
        if (!class_exists('PDO')) {
            $this->_failConnection("-1", "PDO extension is not loaded", "PDO");
            return;
        }

        $path = isset($dsn['path']) ? (string)$dsn['path'] : '';
        if ($path === '') {
            $this->_failConnection(-1, "SQLite database path is empty", "new PDO");
            return;
        }

        try {
            $this->link = new PDO('sqlite:' . $path, null, null, array(
                PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ));
        } catch (PDOException $e) {
            $this->link = null;
            $this->_failConnection($e->getCode(), $e->getMessage(), 'new PDO');
            return;
        }

        // SQLite has no SET NAMES statement; it is always UTF-8.
    }

    public function createFunction($function_name, $callback, $num_args) {
        return $this->link
            ? $this->link->sqliteCreateFunction($function_name, $callback, $num_args)
            : false;
    }

    public function createAggregate($function_name, $step_func, $finalize_func, $num_args) {
        return $this->link
            ? $this->link->sqliteCreateAggregate($function_name, $step_func, $finalize_func, $num_args)
            : false;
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
                // Not possible
                return true;

            // Perform total calculation.
            case 'GET_TOTAL':
                // TODO: GROUP BY ... -> COUNT(DISTINCT ...)
                $re = '/^
					(?> -- [^\r\n]* | \s+)*
					(\s* SELECT \s+)                                             #1
					(.*?)                                                        #2
					(\s+ FROM \s+ .*?)                                           #3
						((?:\s+ ORDER \s+ BY \s+ .*?)?)                          #4
						((?:\s+ LIMIT \s+ \S+ \s* (?: , \s* \S+ \s*)? )?)  #5
				$/six';
                $m = null;
                if (preg_match($re, $queryMain[0], $m)) {
                    $queryMain[0] = $m[1] . $this->_fieldList2Count($m[2]) . " AS C" . $m[3];
                    $tail = $m[4] . $m[5];
                    $skipTail = substr_count($tail, '?');
                    if ($skipTail) {
                        array_splice($queryMain, -$skipTail);
                    }
                }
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
