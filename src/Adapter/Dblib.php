<?php

namespace DbSimple\Adapter;

use DbSimple\Database;
use DbSimple\AdapterInterface;
use DbSimple\DatabaseInterface;
use Exception;
use PDO;
use PDOException;

/**
 * Database class for Mssql/Dblib for Unix system.
 */
class Dblib extends Database implements AdapterInterface, DatabaseInterface {

    /** @var PDO|null */
    private $link = null;

    public function __construct($dsn) {
        $this->_dsnParsed = $dsn;
        if (!class_exists('PDO')) {
            return $this->_setLastError("-1", "PDO extension is not loaded", "PDO");
        }

        $base = isset($dsn['path']) ? preg_replace('{^/}s', '', (string)$dsn['path']) : '';
        $dsn['path'] = $base;
        $user = isset($dsn['user']) ? $dsn['user'] : '';
        $pass = isset($dsn['pass']) ? $dsn['pass'] : '';

        try {
            $options = array(PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT);

            if (!empty($dsn['socket'])) {
                // Socket connection
                $dsnPdo = 'dblib:unix_socket=' . $dsn['socket'] . ';dbname=' . $base;
                $dsnPdo .= ';charset=' . (!empty($dsn['enc']) ? $dsn['enc'] : 'utf8');
                $this->link = new PDO($dsnPdo, $user, $pass, $options);
            } else if (!empty($dsn['host'])) {
                // Host connection
                $dsnPdo = 'dblib:host=' . $dsn['host']
                    . (empty($dsn['port']) ? '' : ';port=' . (int)$dsn['port'])
                    . ';dbname=' . $base;
                $dsnPdo .= ';charset=' . (!empty($dsn['enc']) ? $dsn['enc'] : 'utf8');
                $this->link = new PDO($dsnPdo, $user, $pass, $options);
            } else {
                throw new Exception("Could not find hostname nor socket in DSN string");
            }
        } catch (PDOException $e) {
            $this->link = null;
            return $this->_setLastError($e->getCode(), $e->getMessage(), 'new PDO');
        } catch (Exception $e) {
            $this->link = null;
            return $this->_setLastError(-1, $e->getMessage(), 'new PDO');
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
            return "`" . str_replace('`', '``', $s) . "`";
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performTransaction($parameters = null) {
        try {
            return $this->link ? $this->link->beginTransaction() : false;
        } catch (\Throwable $e) {
            return $this->_setLastError($e->getCode(), $e->getMessage(), 'START TRANSACTION');
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performCommit() {
        try {
            return $this->link ? $this->link->commit() : false;
        } catch (\Throwable $e) {
            return $this->_setLastError($e->getCode(), $e->getMessage(), 'COMMIT');
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performRollback() {
        try {
            return $this->link ? $this->link->rollBack() : false;
        } catch (\Throwable $e) {
            return $this->_setLastError($e->getCode(), $e->getMessage(), 'ROLLBACK');
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function _performQuery($queryMain) {
        $this->_lastQuery = $queryMain;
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
                // Not possible for SQL Server: SQL_CALC_FOUND_ROWS is MySQL-only.
                return true;

            // Perform total calculation.
            case 'GET_TOTAL':
                // SQL Server has no FOUND_ROWS(); wrap the original query.
                $m = null;
                if (preg_match('/^\s*SELECT\s+(?:DISTINCT\s+)?(.*?)\s+FROM\s+(.*)$/is', $queryMain[0], $m)) {
                    $from = preg_replace('/\s+ORDER\s+BY\s+.*$/is', '', $m[2]);
                    $queryMain = array('SELECT COUNT(*) AS C FROM (' . 'SELECT ' . $m[1] . ' FROM ' . $from . ') AS _dbsimple_cnt');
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
