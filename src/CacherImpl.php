<?php

namespace DbSimple;

/**
 * Thin adapter which turns a callable into a cache backend object.
 *
 * The callable receives the operation name as the first argument:
 *
 *   function ($operation, ...$args) {
 *       // $operation is 'load' or 'save'
 *   }
 *
 * This replaces the old Zend_Cache based CacherImpl which was referenced
 * by Database::setCacher() but was missing from the package.
 */
class CacherImpl {

    /** @var callable */
    private $callback;

    /**
     * @param callable $callback
     */
    public function __construct($callback) {
        if (!is_callable($callback)) {
            throw new \InvalidArgumentException('Cache handler must be callable.');
        }
        $this->callback = $callback;
    }

    /**
     * Load cached data by id.
     *
     * @param string $id
     * @return mixed Serialized data or false on miss.
     */
    public function load($id) {
        return call_user_func($this->callback, 'load', $id);
    }

    /**
     * Save data into cache.
     *
     * @param mixed $data
     * @param string $id
     * @param array $tags
     * @param int|false $lifetime
     * @return mixed
     */
    public function save($data, $id, $tags = array(), $lifetime = false) {
        return call_user_func($this->callback, 'save', $data, $id, $tags, $lifetime);
    }

}
