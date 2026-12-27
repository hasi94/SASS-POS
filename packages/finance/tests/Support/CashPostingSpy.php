<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Support;

use Closure;
use Flexipos\Contracts\Finance\PostedEntry;
use Flexipos\Contracts\Finance\PostingRequest;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Contracts\Finance\ReversalRequest;

/**
 * A spy over the real posting service (T-042 plan steps E1 and E2): it records
 * every request, in call order, then delegates. `$beforePost` and
 * `$beforeReverse` run first, so a test can slip a competing commit in between
 * the handler's checks and the service's own (AC-54, AC-66): the stand-in has
 * no second connection to race with.
 */
final class CashPostingSpy implements PostingService
{
    /** @var list<PostingRequest> */
    public array $posted = [];

    /** @var list<ReversalRequest> */
    public array $reversed = [];

    /**
     * @param  (Closure(PostingRequest): void)|null  $beforePost
     * @param  (Closure(ReversalRequest): void)|null  $beforeReverse
     */
    public function __construct(
        private readonly PostingService $inner,
        private readonly ?Closure $beforePost = null,
        private readonly ?Closure $beforeReverse = null,
    ) {}

    public function post(PostingRequest $request): PostedEntry
    {
        $this->posted[] = $request;

        if ($this->beforePost !== null) {
            ($this->beforePost)($request);
        }

        return $this->inner->post($request);
    }

    public function reverse(ReversalRequest $request): PostedEntry
    {
        $this->reversed[] = $request;

        if ($this->beforeReverse !== null) {
            ($this->beforeReverse)($request);
        }

        return $this->inner->reverse($request);
    }
}
