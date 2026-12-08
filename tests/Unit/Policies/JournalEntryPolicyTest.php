<?php

namespace Tests\Unit\Policies;

use App\Models\JournalEntry;
use App\Models\User;
use App\Policies\JournalEntryPolicy;
use Tests\TestCase;

class JournalEntryPolicyTest extends TestCase
{
    public function test_manual_posted_entry_can_be_corrected_or_voided(): void
    {
        $user = new User();
        $user->is_super_admin = true;
        $entry = (new JournalEntry())->forceFill(['status' => 'posted', 'is_system_generated' => false]);
        $policy = new JournalEntryPolicy();

        $this->assertTrue($policy->update($user, $entry));
        $this->assertTrue($policy->delete($user, $entry));
    }

    public function test_source_and_void_entries_cannot_be_corrected_or_voided_even_by_super_admin(): void
    {
        $user = new User();
        $user->is_super_admin = true;
        $policy = new JournalEntryPolicy();

        foreach ([
            ['status' => 'posted', 'is_system_generated' => true],
            ['status' => 'posted', 'reference_type' => 'invoice', 'reference_id' => 1],
            ['status' => 'void'],
        ] as $attributes) {
            $entry = (new JournalEntry())->forceFill($attributes);
            $this->assertNull($policy->before($user, 'update'));
            $this->assertFalse($policy->update($user, $entry));
            $this->assertFalse($policy->delete($user, $entry));
        }
    }
}
