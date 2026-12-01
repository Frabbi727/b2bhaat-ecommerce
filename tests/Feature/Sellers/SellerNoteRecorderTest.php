<?php

declare(strict_types=1);

namespace Tests\Feature\Sellers;

use App\Models\Role;
use App\Models\SellerAdminNote;
use App\Models\User;
use App\Services\Sellers\SellerNoteRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class SellerNoteRecorderTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_records_a_note_with_author(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Administrator'])->id,
        ]);
        $seller = User::factory()->create();

        $note = app(SellerNoteRecorder::class)->record($seller->id, SellerAdminNote::KIND_NOTE, 'Phone e kotha holo', $admin);

        $this->assertDatabaseHas('seller_admin_notes', [
            'id' => $note->id,
            'seller_id' => $seller->id,
            'author_id' => $admin->id,
            'kind' => 'note',
            'body' => 'Phone e kotha holo',
        ]);
    }

    public function test_a_system_note_has_no_author(): void
    {
        $seller = User::factory()->create();

        $note = app(SellerNoteRecorder::class)->record($seller->id, SellerAdminNote::KIND_SMS_REMINDER, 'Reminder sent');

        $this->assertNull($note->fresh()->author_id);
    }

    public function test_notes_cannot_be_edited_or_deleted(): void
    {
        $note = SellerAdminNote::factory()->create(['body' => 'Original']);

        try {
            $note->update(['body' => 'Changed']);
            $this->fail('Update should throw.');
        } catch (LogicException) {
        }

        try {
            $note->delete();
            $this->fail('Delete should throw.');
        } catch (LogicException) {
        }

        $this->assertSame('Original', $note->fresh()->body);
    }
}
