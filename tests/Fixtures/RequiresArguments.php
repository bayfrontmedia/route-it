<?php

namespace Bayfront\RouteIt\Tests\Fixtures;

class RequiresArguments
{

    private string $value;

    public function __construct(string $value)
    {
        $this->value = $value;
    }

    /**
     * @return string
     */
    public function show(): string
    {
        return $this->value;
    }

}
