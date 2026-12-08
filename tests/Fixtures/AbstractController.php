<?php

namespace Bayfront\RouteIt\Tests\Fixtures;

abstract class AbstractController
{

    /**
     * @return string
     */
    public function show(): string
    {
        return 'show';
    }

}
