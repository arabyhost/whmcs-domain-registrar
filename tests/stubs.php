<?php

// The few WHMCS classes the module touches, as small as they can be, so its functions run without WHMCS.

namespace WHMCS\Database {
    class Capsule
    {
        /** @var array<int, string> domain id => expirydate */
        public static $expiry = [];

        private $id;

        public static function table($name)
        {
            return new self();
        }

        public function where($column, $value)
        {
            $this->id = $value;

            return $this;
        }

        public function value($column)
        {
            return isset(self::$expiry[$this->id]) ? self::$expiry[$this->id] : null;
        }
    }
}

namespace WHMCS\Domains\DomainLookup {
    class ResultsList extends \ArrayObject {}

    class SearchResult
    {
        const STATUS_NOT_REGISTERED = 'available for registration';

        const STATUS_REGISTERED = 'registered';

        const STATUS_RESERVED = 'reserved';

        const STATUS_UNKNOWN = 'unknown';

        const STATUS_TLD_NOT_SUPPORTED = 'not supported';

        public $sld;

        public $tld;

        public $status;

        public function __construct($sld, $tld)
        {
            $this->sld = $sld;
            $this->tld = $tld;
        }

        public function setStatus($status)
        {
            $this->status = $status;

            return $this;
        }
    }
}

namespace WHMCS\Results {
    class ResultsList extends \ArrayObject {}
}

namespace WHMCS\Domain\TopLevel {
    class ImportItem
    {
        /** @var array<string, mixed> */
        public $set = [];

        public function __call($method, $arguments)
        {
            $this->set[lcfirst(substr($method, 3))] = $arguments[0];

            return $this;
        }
    }
}
