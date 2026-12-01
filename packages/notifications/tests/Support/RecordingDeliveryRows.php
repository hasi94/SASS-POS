<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Support;

use Flexipos\Notifications\Deliveries\DeliveryRows;

/**
 * A `DeliveryRows` that records which by-id read a caller used (T-040b
 * step 26), so a test can prove `DatabaseDeliveryLinks` takes the shared-lock
 * read and no other. Every read still runs for real.
 */
final class RecordingDeliveryRows extends DeliveryRows
{
    /** @var list<string> */
    public array $calls = [];

    public function forShare(int $id): ?object
    {
        $this->calls[] = 'forShare:'.$id;

        return parent::forShare($id);
    }

    public function findUnlocked(int $id): ?object
    {
        $this->calls[] = 'findUnlocked:'.$id;

        return parent::findUnlocked($id);
    }

    public function forUpdate(int $id): ?object
    {
        $this->calls[] = 'forUpdate:'.$id;

        return parent::forUpdate($id);
    }
}
