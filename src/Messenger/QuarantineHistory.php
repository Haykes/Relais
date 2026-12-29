<?php

declare(strict_types=1);

namespace App\Messenger;

/**
 * Read-only projection for inspecting rejections without access to the original bytes.
 *
 * @phpstan-type RejectionSummary array{topic:string,partition_id:int,kafka_offset:int,reason:string,last_seen_at:string}
 */
interface QuarantineHistory
{
    /**
     * List the latest broker positions and reason codes in descending order of last observation.
     *
     * @return list<RejectionSummary>
     */
    public function recent(): array;
}
