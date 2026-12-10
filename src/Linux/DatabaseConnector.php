<?php

declare(strict_types=1);

namespace WpasmPhp\Linux;

use WpasmPhp\Linux\Fd\FileDescription;

/** An in-process database server: connect() returns the guest's end of a new connection. */
interface DatabaseConnector
{
    public function connect(): FileDescription;
}
