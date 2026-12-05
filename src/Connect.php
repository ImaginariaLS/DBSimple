<?php

namespace DbSimple;

use DbSimple\Exception\DatabaseException;

/**
 * Используйте константу DBSIMPLE_SKIP в качестве подстановочного значения чтобы пропустить опцональный SQL блок.
 */
if (!defined('DBSIMPLE_SKIP')) {
    define('DBSIMPLE_SKIP', log(0));
}
/**
 * Имена специализированных колонок в резальтате,
 * которые используются как ключи в результирующем массиве
 */
if (!defined('DBSIMPLE_ARRAY_KEY')) {
    define('DBSIMPLE_ARRAY_KEY', 'ARRAY_KEY');   // hash-based resultset support
}
if (!defined('DBSIMPLE_PARENT_KEY')) {
    define('DBSIMPLE_PARENT_KEY', 'PARENT_KEY'); // forrest-based resultset support
}

/**
 * Класс обертка для DbSimple
 *
 * нужен для ленивой инициализации коннекта к базе
 *
 * @package DbSimple
 */
class Connect
{
    /**
     * Error levels that are not suppressible by the @ operator.
     * Mirrors PHPUnit's detection: under @ only these bits remain set.
     */
    private const INSUPPRESSIBLE_LEVELS = E_ERROR | E_PARSE | E_CORE_ERROR
        | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /** @var Database|null База данных */
    protected $DbSimple;

    /** @var string|array DSN подключения */
    protected $DSN;

    /** @var string Тип базы данных */
    protected $shema;

    /** @var array Что выставить при коннекте */
    protected $init;

    /** @var int|string|null код ошибки */
    public $error = null;

    /** @var string|null сообщение об ошибке */
    public $errmsg = null;

    /** @var callable|false|null обработчик ошибок; false отключает обработчик */
    private $errorHandler = null;
    private $_cachePrefix = '';
    private $_identPrefix = null;
    private $_logger = null;
    private $_cacher = null;

    /**
     * Конструктор только запоминает переданный DSN
     * создание класса и коннект происходит позже
     *
     * @param string|array $dsn DSN строка БД
     */
    public function __construct($dsn)
    {
        $this->DbSimple = null;
        $this->DSN = $dsn;
        $this->init = array();

        $scheme = is_array($dsn)
            ? (isset($dsn['scheme']) ? $dsn['scheme'] : '')
            : (string)$dsn;
        $pos = strpos($scheme, ':');
        $this->shema = ucfirst(strtolower($pos === false ? $scheme : substr($scheme, 0, $pos)));
    }

    /**
     * Взять базу из пула коннектов
     *
     * @param string|array $dsn DSN строка БД
     * @return Connect
     */
    public static function get($dsn)
    {
        static $pool = array();
        $key = is_array($dsn) ? serialize($dsn) : (string)$dsn;
        if (!isset($pool[$key])) {
            $pool[$key] = new self($dsn);
        }
        return $pool[$key];
    }

    /**
     * Возвращает тип базы данных
     *
     * @return string имя типа БД
     */
    public function getShema()
    {
        return $this->shema;
    }

    /**
     * Alias for getShema() with correct spelling.
     *
     * @return string
     */
    public function getSchema()
    {
        return $this->shema;
    }

    /**
     * Коннект при первом запросе к базе данных
     */
    public function __call($method, $params)
    {
        $this->initConnection();
        if ($this->DbSimple === null) {
            return null;
        }
        return call_user_func_array(array($this->DbSimple, $method), $params);
    }

    /**
     * mixed selectPage(int &$total, string $query [, $arg1] [,$arg2] ...)
     * Функцию нужно вызвать отдельно из-за передачи по ссылке
     */
    public function selectPage(&$total, $query)
    {
        $this->initConnection();
        if ($this->DbSimple === null) {
            $total = false;
            return null;
        }
        $args = func_get_args();
        $args[0] = &$total;
        return call_user_func_array(array($this->DbSimple, 'selectPage'), $args);
    }

    /**
     * Ленивая инициализация соединения.
     */
    private function initConnection()
    {
        if ($this->DbSimple === null) {
            $this->connect($this->DSN);
        }
    }

    /**
     * Подключение к базе данных
     * @param string|array $dsn DSN строка БД
     */
    public function connect($dsn)
    {
        $parsed = $this->parseDSN($dsn);
        if (!$parsed || empty($parsed['scheme'])) {
            $this->raiseError('Ошибка разбора строки DSN', $dsn);
            return;
        }

        $this->shema = ucfirst(strtolower($parsed['scheme']));
        $class = Generic::getAdapterClass($parsed['scheme']);
        if (!class_exists($class)) {
            $this->raiseError("Unknown database driver: " . $parsed['scheme'] . ".", $parsed);
            return;
        }

        $this->DbSimple = new $class($parsed);
        $this->errmsg = &$this->DbSimple->errmsg;
        $this->error = &$this->DbSimple->error;

        $prefix = isset($parsed['prefix']) ? $parsed['prefix']
            : (isset($parsed['ident_prefix']) ? $parsed['ident_prefix'] : $this->_identPrefix);
        if ($prefix) {
            $this->DbSimple->setIdentPrefix($prefix);
        }
        if ($this->_cachePrefix) {
            $this->DbSimple->setCachePrefix($this->_cachePrefix);
        }
        if ($this->_cacher) {
            $this->DbSimple->setCacher($this->_cacher);
        }
        if ($this->_logger) {
            $this->DbSimple->setLogger($this->_logger);
        }

        $this->DbSimple->setErrorHandler(
            $this->errorHandler !== null ? $this->errorHandler : array($this, 'errorHandler')
        );

        //выставление переменных
        foreach ($this->init as $query) {
            call_user_func_array(array($this->DbSimple, 'query'), $query);
        }

        $this->init = array();
    }

    /**
     * Вызывает текущий обработчик ошибок, либо стандартный.
     *
     * @param string $msg
     * @param mixed $info
     */
    private function raiseError($msg, $info)
    {
        if ($this->errorHandler === false) {
            return;
        }
        if ($this->errorHandler === null) {
            $this->errorHandler($msg, $info);
            return;
        }
        call_user_func($this->errorHandler, $msg, $info);
    }

    /**
     * Стандартный обработчик ошибок.
     *
     * При активном @-подавлении ничего не делает, иначе бросает DatabaseException.
     * В PHP 8 оператор @ не сбрасывает error_reporting() в 0, поэтому проверяем
     * остаток, который не может быть подавлен (как это делает PHPUnit).
     *
     * @param string $msg Сообщение об ошибке
     * @param mixed $info Подробная информация о контексте ошибки
     * @throws DatabaseException
     */
    public function errorHandler($msg, $info)
    {
        $suppressed = (error_reporting() & ~self::INSUPPRESSIBLE_LEVELS) === 0;
        if ($suppressed) {
            return;
        }
        throw new DatabaseException((string)$msg, is_array($info) ? $info : array());
    }

    /**
     * Выставляет запрос для инициализации
     *
     * @param string $query запрос
     */
    public function addInit($query)
    {
        $args = func_get_args();
        if ($this->DbSimple !== null) {
            return call_user_func_array(array($this->DbSimple, 'query'), $args);
        }
        $this->init[] = $args;
        return null;
    }

    /**
     * Устанавливает новый обработчик ошибок
     * Обработчик получает 2 аргумента:
     * - сообщение об ошибке
     * - массив (код, сообщение, запрос, контекст)
     *
     * @param callable|null|false $handler обработчик ошибок
     * <br>  null - по умолчанию
     * <br>  false - отключен
     * @return callable|null|false предыдущий обработчик
     */
    public function setErrorHandler($handler)
    {
        $prev = $this->errorHandler;
        $this->errorHandler = $handler;
        if ($this->DbSimple) {
            $this->DbSimple->setErrorHandler($handler);
        }
        return $prev;
    }

    /**
     * callback setLogger(callback $logger)
     * Set query logger called before each query is executed.
     * Returns previous logger.
     */
    public function setLogger($logger)
    {
        $prev = $this->_logger;
        $this->_logger = $logger;
        if ($this->DbSimple) {
            $this->DbSimple->setLogger($logger);
        }
        return $prev;
    }

    /**
     * callback setCacher(callback|object $cacher)
     * Set cache mechanism called during each query if specified.
     * Returns previous handler.
     */
    public function setCacher($cacher = null)
    {
        $prev = $this->_cacher;
        $this->_cacher = $cacher;
        if ($this->DbSimple) {
            $this->DbSimple->setCacher($cacher);
        }
        return $prev;
    }

    /**
     * string setIdentPrefix($prx)
     * Set identifier prefix used for $_ placeholder.
     */
    public function setIdentPrefix($prx)
    {
        $old = $this->_identPrefix;
        if ($prx !== null) {
            $this->_identPrefix = $prx;
        }
        if ($this->DbSimple) {
            $this->DbSimple->setIdentPrefix($prx);
        }
        return $old;
    }

    /**
     * string setCachePrefix($prx)
     * Set cache prefix used in key caclulation.
     */
    public function setCachePrefix($prx)
    {
        $old = $this->_cachePrefix;
        if ($prx !== null) {
            $this->_cachePrefix = $prx;
        }
        if ($this->DbSimple) {
            $this->DbSimple->setCachePrefix($prx);
        }
        return $old;
    }

    /**
     * Разбирает строку DSN в массив параметров подключения к базе
     *
     * @param string|array $dsn строка DSN для разбора
     * @return array|null Параметры коннекта
     */
    protected function parseDSN($dsn)
    {
        return Generic::parseDSN($dsn);
    }

}
