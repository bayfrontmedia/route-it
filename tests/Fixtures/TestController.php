<?php

declare(strict_types=1);

namespace Bayfront\RouteIt\Tests\Fixtures;

class TestController
{

    /**
     * @param array<mixed> $params
     * @return array<mixed>
     */
    public function show(array $params): array
    {
        return ['show' => $params];
    }

    /**
     * @param array<mixed> $params
     * @return string
     */
    public static function staticMethod(array $params): string
    {
        return 'static';
    }

    /**
     * @return string
     */
    private function hidden(): string
    {
        return 'hidden';
    }

    /**
     * @param string $name
     * @param array<mixed> $arguments
     * @return string
     */
    public function __call(string $name, array $arguments): string
    {
        return $this->hidden();
    }

}
