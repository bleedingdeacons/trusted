<?php

declare(strict_types=1);

namespace Trusted\Service;

// Prevent direct access
if (! defined('ABSPATH')) {
    exit;
}

use InvalidArgumentException;
use Trusted\Contracts\AssignmentRepositoryInterface;
use Trusted\Contracts\RotaRepositoryInterface;
use Trusted\Domain\ShiftTime;
use Unity\Members\Interfaces\Member as UnityMember;

/**
 * Reusable shift sign-up logic, decoupled from the admin REST controller.
 *
 * Lets a verified telephone responder be attached to existing shifts, enforcing
 * the calendar's rules (responder-only, one member per shift). It can read the
 * day's shifts in an anonymised form for a member to choose from. It is
 * deliberately read + assign only — it exposes no way to create, edit or delete
 * shifts.
 *
 * Consumed both by Trusted's own admin controller and by sibling plugins (e.g.
 * a member-facing sign-up app) that resolve it from Unity's container after
 * authenticating the member.
 */
final class ShiftSignup
{
    public function __construct(
        private RotaRepositoryInterface $rota,
        private AssignmentRepositoryInterface $assignments,
    ) {
    }

    /**
     * The day's shifts for a member to choose from.
     *
     * For a filled shift it carries the assigned responder's display name (so a
     * member can see who is covering it) and member ID, but never their email or
     * telephone: a caller that shows those looks them up by the ID, under its own
     * rules. Open shifts carry an empty `assignee` and an `assignee_id` of 0.
     *
     * When $memberId is given, each shift is flagged `is_mine` so the caller can
     * offer that member a way to remove their own sign-up.
     *
     * @return array<int, array{id:int, date:string, start:string, end:string, label:string, is_open:bool, assignee:string, assignee_id:int, is_mine:bool}>
     */
    public function openShiftsForDate(string $date, ?string $memberId = null): array
    {
        $out = [];

        foreach ($this->rota->findForDate($date) as $slot) {
            $assignments = $slot->assignments();
            $isOpen      = $assignments === [];

            $assignee   = '';
            $assigneeId = 0;
            $isMine     = false;
            if (! $isOpen) {
                $member     = $assignments[0]->member();
                $assignee   = $member !== null ? $member->name() : '';
                $assigneeId = (int) $assignments[0]->memberId();
                $isMine     = $memberId !== null && $assignments[0]->memberId() === $memberId;
            }

            $out[] = [
                'id'          => (int) $slot->id(),
                'date'        => $slot->slotDate(),
                'start'       => $slot->startTime(),
                'end'         => ShiftTime::toShown($slot->endTime()),
                'label'       => $slot->label(),
                'is_open'     => $isOpen,
                'assignee'    => $assignee,
                'assignee_id' => $assigneeId,
                'is_mine'     => $isMine,
            ];
        }

        return $out;
    }

    /**
     * Remove a responder's own sign-up from a shift.
     *
     * Deletes the assignment only when it belongs to the given member, so a
     * member can never remove someone else's sign-up. Returns false when the
     * member has no assignment on that shift (nothing to remove). The member MUST
     * be a telephone responder — passing a non-responder is a programming error
     * and throws, mirroring assignResponder().
     */
    public function removeResponder(UnityMember $member, int $rotaId): bool
    {
        if (! $member->isTelephoneResponder()) {
            throw new InvalidArgumentException('Member is not a telephone responder.');
        }

        $memberId = (string) $member->getId();

        foreach ($this->assignments->findByRota($rotaId) as $assignment) {
            if ($assignment->memberId() === $memberId && $assignment->id() !== null) {
                return $this->assignments->delete((int) $assignment->id());
            }
        }

        return false;
    }

    /**
     * Assign a telephone responder to the given shifts.
     *
     * One member per shift: any slot that is missing or already filled is
     * skipped (not an error) and reported back, so a caller can tell the member
     * what was left out. The member MUST be a telephone responder — callers are
     * expected to verify this first; passing a non-responder is a programming
     * error and throws.
     *
     * @param int[] $rotaIds
     * @return array{assigned: array<int, array<string, mixed>>, skipped: array<int, array{rota_id:int, reason:string}>}
     */
    public function assignResponder(UnityMember $member, array $rotaIds, string $notes = ''): array
    {
        if (! $member->isTelephoneResponder()) {
            throw new InvalidArgumentException('Member is not a telephone responder.');
        }

        $memberId = (string) $member->getId();
        $assigned = [];
        $skipped  = [];

        foreach ($this->normaliseIds($rotaIds) as $rotaId) {
            if ($this->rota->find($rotaId) === null) {
                $skipped[] = ['rota_id' => $rotaId, 'reason' => 'not_found'];
                continue;
            }

            // Atomic claim: the database's UNIQUE(rota_id) constraint decides
            // whether the slot was open, so two concurrent sign-ups can never
            // both land. A null result means it was already taken.
            $saved = $this->assignments->assignIfOpen($rotaId, $memberId, $notes);
            if ($saved === null) {
                $skipped[] = ['rota_id' => $rotaId, 'reason' => 'full'];
                continue;
            }

            $assigned[] = $saved->toArray();
        }

        return ['assigned' => $assigned, 'skipped' => $skipped];
    }

    /**
     * De-duplicate to a unique list of positive ints.
     *
     * @param int[] $ids
     * @return int[]
     */
    private function normaliseIds(array $ids): array
    {
        $clean = [];

        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $clean[$id] = $id;
            }
        }

        return array_values($clean);
    }
}
