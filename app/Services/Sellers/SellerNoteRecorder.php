<?php

declare(strict_types=1);

namespace App\Services\Sellers;

use App\Models\SellerAdminNote;
use App\Models\User;

class SellerNoteRecorder
{
    /**
     * Append a note to a seller's history. A null author marks a system-written note.
     */
    public function record(int $sellerId, string $kind, string $body, ?User $author = null): SellerAdminNote
    {
        return SellerAdminNote::create([
            'seller_id' => $sellerId,
            'author_id' => $author?->id,
            'kind' => $kind,
            'body' => $body,
        ]);
    }
}
