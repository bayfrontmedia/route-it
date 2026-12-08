<?php

namespace Bayfront\RouteIt\Tests\Fixtures;

use Stringable;

class StringableValue implements Stringable
{

    public function __toString(): string
    {
        return 'stringable';
    }

}
