<?php

namespace DbSimple\Adapter;

use DbSimple\BlobInterface;

class MysqliBlob implements BlobInterface {

    // MySQL does not support separate BLOB fetching.
    private $blobdata = null;
    private $curSeek = 0;

    /** @var mixed Database reference, kept for backward compatibility. */
    private $database;

    public function __construct(&$database, $blobdata = null) {
        $this->database = $database;
        $this->blobdata = $blobdata;
        $this->curSeek = 0;
    }

    /**
     * {@inheritdoc}
     */
    public function read($len) {
        $data = (string)$this->blobdata;
        $p = $this->curSeek;
        $this->curSeek = min($this->curSeek + (int)$len, strlen($data));
        return substr($data, $p, (int)$len);
    }

    /**
     * {@inheritdoc}
     */
    public function write($data) {
        $this->blobdata .= $data;
    }

    /**
     * {@inheritdoc}
     */
    public function close() {
        return $this->blobdata;
    }

    /**
     * {@inheritdoc}
     */
    public function length() {
        return strlen((string)$this->blobdata);
    }

    /**
     * Database reference used when the blob was created.
     *
     * @return mixed
     */
    public function getDatabase() {
        return $this->database;
    }

}
