<?php

declare(strict_types=1);

namespace Bayfront\RouteIt\Tests\Fixtures;

use Bayfront\HttpResponse\Emitter\EmitterInterface;

/**
 * Records what a response sends, instead of sending it.
 */
final class RecordingEmitter implements EmitterInterface
{

    public ?int $status = null;

    /**
     * @var list<string>
     */
    public array $headers = [];

    public string $body = '';

    /**
     * @param string|null $headers_sent_at Where output started ("file:line"), to simulate headers already being sent
     */
    public function __construct(private readonly ?string $headers_sent_at = null)
    {
    }

    public function headersSentAt(): ?string
    {
        return $this->headers_sent_at;
    }

    public function status(int $code): void
    {
        $this->status = $code;
    }

    public function removeHeader(string $name): void
    {
    }

    public function header(string $line, bool $replace): void
    {
        $this->headers[] = $line;
    }

    public function body(string $body): void
    {
        $this->body .= $body;
    }

    public function file(string $path): void
    {
    }

}
