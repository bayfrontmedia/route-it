<?php

declare(strict_types=1);

namespace Bayfront\RouteIt\Tests\Fixtures;

class RequiresArguments
{

    public function __construct(public string $value)
    {
    }

    /**
     * @return string
     */
    public function show(): string
    {
        return $this->value;
    }

}
