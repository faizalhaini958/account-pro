<?php

namespace App\Policies;

use App\Models\JournalEntry;
use App\Models\User;

class JournalEntryPolicy extends BasePolicy
{
    protected string $module = 'accounting';

    public function before(User $user, string $ability): ?bool
    {
        // Entry integrity rules apply to super admins as well.
        return in_array($ability, ['update', 'delete'], true) ? null : parent::before($user, $ability);
    }

    /**
     * Determine whether the user can post the journal entry.
     */
    public function post(User $user, JournalEntry $journal): bool
    {
        if (! $user->hasPermission('accounting.approve')) {
            return false;
        }

        return $journal->status === 'draft';
    }

    /**
     * Determine whether the user can reverse the journal entry.
     */
    public function reverse(User $user, JournalEntry $journal): bool
    {
        if (! $user->hasPermission('accounting.approve')) {
            return false;
        }

        return $journal->status === 'posted';
    }

    /**
     * Determine whether the user can update the journal entry.
     */
    public function update(User $user, $journal): bool
    {
        if (! $user->isSuperAdmin() && ! $user->hasPermission('accounting.edit')) {
            return false;
        }

        return ! $journal->is_system_generated
            && ! $journal->reference_type
            && ! $journal->reference_id
            && in_array($journal->status, ['draft', 'posted'], true);
    }

    /**
     * Determine whether the user can delete the journal entry.
     */
    public function delete(User $user, $journal): bool
    {
        if (! $user->isSuperAdmin() && ! $user->hasPermission('accounting.delete')) {
            return false;
        }

        return ! $journal->is_system_generated
            && ! $journal->reference_type
            && ! $journal->reference_id
            && in_array($journal->status, ['draft', 'posted'], true);
    }
}
