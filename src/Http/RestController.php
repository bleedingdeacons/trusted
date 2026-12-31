<?php

declare(strict_types=1);

namespace Trusted\Http;

// Prevent direct access
if (! defined('ABSPATH')) {
    exit;
}

use Trusted\Contracts\AssignmentRepositoryInterface;
use Trusted\Contracts\RotaFactoryInterface;
use Trusted\Contracts\RotaRepositoryInterface;
use Trusted\Service\GapFinder;
use Trusted\Service\ShiftSignup;
use Trusted\Support\MemberPresenter;
use Trusted\Template\TemplateApplicator;
use Unity\Members\Interfaces\Member as UnityMember;
use Unity\Members\Interfaces\MemberRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * All read/write traffic from the calendar goes through these endpoints under
 * the `trusted/v1` namespace. Every route requires the Trusted capability.
 */
final class RestController
{
    public const REST_NAMESPACE = 'trusted/v1';

    public function __construct(
        private RotaRepositoryInterface $rota,
        private AssignmentRepositoryInterface $assignments,
        private MemberRepository $members,
        private TemplateApplicator $applicator,
        private RotaFactoryInterface $rotaFactory,
        private ShiftSignup $signup,
        private GapFinder $gaps = new GapFinder(),
    ) {
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/week/(?P<start>\d{4}-\d{2}-\d{2})', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getWeek'],
                'permission_callback' => [$this, 'can'],
                'args'                => [
                    'start' => ['validate_callback' => [$this, 'isDate']],
                ],
            ],
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$this, 'clearWeek'],
                'permission_callback' => [$this, 'can'],
                'args'                => [
                    'start' => ['validate_callback' => [$this, 'isDate']],
                ],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/week/(?P<start>\d{4}-\d{2}-\d{2})/assignments', [
            'methods'             => WP_REST_Server::DELETABLE,
            'callback'            => [$this, 'clearWeekAssignments'],
            'permission_callback' => [$this, 'can'],
            'args'                => [
                'start' => ['validate_callback' => [$this, 'isDate']],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/rota', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'createSlot'],
            'permission_callback' => [$this, 'can'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/rota/(?P<id>\d+)', [
            [
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => [$this, 'updateSlot'],
                'permission_callback' => [$this, 'can'],
            ],
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$this, 'deleteSlot'],
                'permission_callback' => [$this, 'can'],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/assignment', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'createAssignment'],
            'permission_callback' => [$this, 'can'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/assignments', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'bulkAssign'],
            'permission_callback' => [$this, 'can'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/assignment/(?P<id>\d+)', [
            'methods'             => WP_REST_Server::DELETABLE,
            'callback'            => [$this, 'deleteAssignment'],
            'permission_callback' => [$this, 'can'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/members', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$this, 'getMembers'],
            'permission_callback' => [$this, 'can'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/templates', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$this, 'getTemplates'],
            'permission_callback' => [$this, 'can'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/apply-template', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'applyTemplate'],
            'permission_callback' => [$this, 'can'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/template-from-week', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'createTemplateFromWeek'],
            'permission_callback' => [$this, 'can'],
        ]);
    }

    // --- Permission / validation -------------------------------------------

    public function can(): bool
    {
        $capability = (string) apply_filters('trusted_capability', 'manage_options');

        return current_user_can($capability);
    }

    public function isDate(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        // createFromFormat() overflows silently rather than failing:
        // "2026-02-31" parses happily and becomes 2026-03-03, and "2026-13-01"
        // becomes 2027-01-01. Round-tripping the parsed date back through the
        // format is what rejects a date that does not exist.
        return $date instanceof \DateTimeImmutable && $date->format('Y-m-d') === $value;
    }

    // --- Endpoints ----------------------------------------------------------

    public function getWeek(WP_REST_Request $request): WP_REST_Response
    {
        $weekStart = $this->mondayOf((string) $request['start']);
        $slots     = $this->rota->findForWeek($weekStart);

        // Group slots into the seven days, always returning all 7.
        $byDate = [];
        for ($i = 0; $i < 7; $i++) {
            $byDate[$this->addDays($weekStart, $i)] = [];
        }

        foreach ($slots as $slot) {
            if (isset($byDate[$slot->slotDate()])) {
                $byDate[$slot->slotDate()][] = $slot;
            }
        }

        // Each day's gaps depend on the day before, whose overnight shifts
        // cover its early hours. For Monday that is the previous week's
        // Sunday, which is fetched for this and nothing else — its slots are
        // not part of the week shown.
        $previousDay = $this->rota->findForDate($this->addDays($weekStart, -1));

        $days = [];
        foreach ($byDate as $date => $daySlots) {
            $days[] = [
                'date'    => $date,
                'weekday' => (int) (new \DateTimeImmutable($date))->format('N'),
                'slots'   => array_map(static fn ($slot): array => $slot->toArray(), $daySlots),
                'gaps'    => $this->gaps->forDay($daySlots, $previousDay),
            ];
            $previousDay = $daySlots;
        }

        return new WP_REST_Response([
            'week_start' => $weekStart,
            'days'       => $days,
        ]);
    }

    /**
     * Delete every shift in the displayed week — but only while the week is
     * unstarted (no member assigned to any slot). A week that already has
     * assignments is refused (409); the assignments must be removed first. This
     * mirrors the calendar, which only offers "Clear week" when nothing is
     * assigned, and guards the same rule server-side.
     */
    public function clearWeek(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $weekStart = $this->mondayOf((string) $request['start']);
        $slots     = $this->rota->findForWeek($weekStart);

        foreach ($slots as $slot) {
            if ($slot->assignments() !== []) {
                return new WP_Error(
                    'trusted_week_not_empty',
                    __('This week has assigned shifts. Remove the assignments before clearing the week.', 'trusted'),
                    ['status' => 409]
                );
            }
        }

        $deleted = $this->rota->deleteWeek($weekStart);

        return new WP_REST_Response(['deleted' => $deleted, 'week_start' => $weekStart]);
    }

    /**
     * Remove every member assignment in the displayed week, leaving the shifts
     * themselves in place. Frees the whole week for re-assignment in one go.
     */
    public function clearWeekAssignments(WP_REST_Request $request): WP_REST_Response
    {
        $weekStart = $this->mondayOf((string) $request['start']);
        $deleted   = 0;

        foreach ($this->rota->findForWeek($weekStart) as $slot) {
            foreach ($slot->assignments() as $assignment) {
                if ($assignment->id() !== null && $this->assignments->delete((int) $assignment->id())) {
                    $deleted++;
                }
            }
        }

        return new WP_REST_Response(['deleted' => $deleted, 'week_start' => $weekStart]);
    }

    public function createSlot(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $date  = $this->sanitiseDate($request->get_param('date'));
        $start = $this->sanitiseTime($request->get_param('start'));
        $end   = $this->sanitiseTime($request->get_param('end'));
        $label = sanitize_text_field((string) $request->get_param('label'));

        if ($date === null || $start === null || $end === null || $label === '') {
            return new WP_Error('trusted_invalid', __('A name, date, start time and end time are all required.', 'trusted'), ['status' => 400]);
        }

        $slot  = $this->rotaFactory->create($date, $start, $end, $label);
        $saved = $this->rota->save($slot);

        return new WP_REST_Response($saved->toArray(), 201);
    }

    public function updateSlot(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id      = (int) $request['id'];
        $current = $this->rota->find($id);

        if ($current === null) {
            return new WP_Error('trusted_not_found', __('Slot not found.', 'trusted'), ['status' => 404]);
        }

        $date  = $this->sanitiseDate($request->get_param('date')) ?? $current->slotDate();
        $start = $this->sanitiseTime($request->get_param('start')) ?? $current->startTime();
        $end   = $this->sanitiseTime($request->get_param('end')) ?? $current->endTime();
        $label = $current->label();

        if ($request->get_param('label') !== null) {
            $label = sanitize_text_field((string) $request->get_param('label'));

            if ($label === '') {
                return new WP_Error('trusted_invalid', __('A shift name is required.', 'trusted'), ['status' => 400]);
            }
        }

        $updated = $this->rotaFactory
            ->create($date, $start, $end, $label, $current->templateId())
            ->withId($id);

        $this->rota->save($updated);

        return new WP_REST_Response($this->rota->find($id)?->toArray());
    }

    public function deleteSlot(WP_REST_Request $request): WP_REST_Response
    {
        $deleted = $this->rota->delete((int) $request['id']);

        return new WP_REST_Response(['deleted' => $deleted]);
    }

    /**
     * Assign a single member to a slot.
     *
     * A shift holds at most one member. If the slot already has someone, the
     * request is rejected (409) and the caller must remove the current assignee
     * before reassigning. Accepts either `member_id` or `member_ids` (the first
     * id is used) for backward compatibility.
     */
    public function createAssignment(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $rotaId    = (int) $request->get_param('rota_id');
        $notes     = sanitize_textarea_field((string) $request->get_param('notes'));
        $memberIds = $this->memberIdsFromRequest($request);

        if ($rotaId <= 0 || $memberIds === []) {
            return new WP_Error('trusted_invalid', __('rota_id and a member_id are required.', 'trusted'), ['status' => 400]);
        }

        $member = $this->resolveMember($memberIds[0]);

        if ($member === null) {
            return new WP_Error('trusted_invalid', __('That member could not be found.', 'trusted'), ['status' => 400]);
        }

        try {
            $result = $this->signup->assignResponder($member, [$rotaId], $notes);
        } catch (\InvalidArgumentException $e) {
            return new WP_Error('trusted_invalid', __('That member is not a telephone responder.', 'trusted'), ['status' => 400]);
        }

        if ($result['assigned'] !== []) {
            return new WP_REST_Response(['created' => $result['assigned'], 'skipped' => []], 201);
        }

        // The single slot was skipped: report why with the matching HTTP status.
        if (($result['skipped'][0]['reason'] ?? '') === 'full') {
            return new WP_Error(
                'trusted_slot_full',
                __('This shift already has a member assigned. Remove them first to reassign.', 'trusted'),
                ['status' => 409]
            );
        }

        return new WP_Error('trusted_not_found', __('Rota slot not found.', 'trusted'), ['status' => 404]);
    }

    /**
     * Assign one member to many slots across the week in a single request.
     *
     * Backs the calendar's member-first bulk panel: the caller sends one
     * `member_id` and a `rota_ids` array. The "one member per shift" rule still
     * holds — any slot that is missing or already filled is skipped (not an
     * error) and reported back so the UI can tell the user what was left out.
     */
    public function bulkAssign(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $memberId = sanitize_text_field((string) $request->get_param('member_id'));
        $notes    = sanitize_textarea_field((string) $request->get_param('notes'));
        $rotaIds  = $this->rotaIdsFromRequest($request);

        if ($memberId === '' || $rotaIds === []) {
            return new WP_Error('trusted_invalid', __('A member and at least one shift are required.', 'trusted'), ['status' => 400]);
        }

        $member = $this->resolveMember($memberId);

        if ($member === null) {
            return new WP_Error('trusted_invalid', __('That member could not be found.', 'trusted'), ['status' => 400]);
        }

        try {
            $result = $this->signup->assignResponder($member, $rotaIds, $notes);
        } catch (\InvalidArgumentException $e) {
            return new WP_Error('trusted_invalid', __('That member is not a telephone responder.', 'trusted'), ['status' => 400]);
        }

        return new WP_REST_Response(['created' => $result['assigned'], 'skipped' => $result['skipped']], 201);
    }

    /**
     * Resolve a member id (numeric string) to a Unity member, or null when it
     * isn't a valid, existing member.
     */
    private function resolveMember(string $memberId): ?UnityMember
    {
        if (! ctype_digit($memberId)) {
            return null;
        }

        $member = $this->members->findById((int) $memberId);

        return $member instanceof UnityMember ? $member : null;
    }

    /**
     * Normalise rota (slot) ids from the request into a unique, positive list.
     *
     * @return int[]
     */
    private function rotaIdsFromRequest(WP_REST_Request $request): array
    {
        $ids = $request->get_param('rota_ids');

        if (! is_array($ids)) {
            return [];
        }

        $clean = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $clean[$id] = $id; // De-duplicate within the request.
            }
        }

        return array_values($clean);
    }

    /**
     * Normalise member ids from the request into a unique, sanitised list.
     *
     * @return string[]
     */
    private function memberIdsFromRequest(WP_REST_Request $request): array
    {
        $ids = $request->get_param('member_ids');

        if (! is_array($ids)) {
            $single = $request->get_param('member_id');
            $ids    = $single !== null && $single !== '' ? [$single] : [];
        }

        $clean = [];
        foreach ($ids as $id) {
            $id = sanitize_text_field((string) $id);
            if ($id !== '') {
                $clean[$id] = $id; // De-duplicate within the request.
            }
        }

        return array_values($clean);
    }

    public function deleteAssignment(WP_REST_Request $request): WP_REST_Response
    {
        $deleted = $this->assignments->delete((int) $request['id']);

        return new WP_REST_Response(['deleted' => $deleted]);
    }

    /**
     * The assignable member list: every Unity member flagged as a telephone
     * responder, adapted to Trusted's shape and optionally filtered by a search
     * term over name / email / telephone.
     */
    public function getMembers(WP_REST_Request $request): WP_REST_Response
    {
        $search = strtolower(trim(sanitize_text_field((string) $request->get_param('search'))));
        $out    = [];

        foreach ($this->members->findTelephoneResponders() as $unityMember) {
            if (! $unityMember instanceof UnityMember) {
                continue;
            }

            $member = MemberPresenter::toMember($unityMember);

            if ($search !== '' && ! $this->memberMatches($member, $search)) {
                continue;
            }

            $out[] = $member->toArray();
        }

        usort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return new WP_REST_Response($out);
    }

    private function memberMatches(\Trusted\Domain\Member $member, string $term): bool
    {
        return str_contains(strtolower($member->name()), $term)
            || str_contains(strtolower($member->email()), $term)
            || str_contains(strtolower($member->telephone()), $term);
    }

    public function getTemplates(): WP_REST_Response
    {
        $options = $this->applicator->options();

        $out = [];
        foreach ($options as $id => $title) {
            $out[] = ['id' => $id, 'title' => $title];
        }

        return new WP_REST_Response($out);
    }

    public function applyTemplate(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $templateId = (int) $request->get_param('template_id');
        $weekStart  = $this->sanitiseDate($request->get_param('week_start'));
        $replace    = (bool) $request->get_param('replace');

        if ($templateId <= 0 || $weekStart === null) {
            return new WP_Error('trusted_invalid', __('template_id and week_start are required.', 'trusted'), ['status' => 400]);
        }

        // Refused before the applicator is asked, so that "replace" never
        // clears a week it has nothing to fill with.
        if (! $this->applicator->exists($templateId)) {
            return new WP_Error('trusted_not_found', __('That template no longer exists. The week has not been changed.', 'trusted'), ['status' => 404]);
        }

        if (! $this->applicator->hasShifts($templateId)) {
            return new WP_Error('trusted_template_empty', __('That template has no shifts. The week has not been changed.', 'trusted'), ['status' => 422]);
        }

        $weekStart = $this->mondayOf($weekStart);
        $created   = $this->applicator->apply($templateId, $weekStart, $replace);

        return new WP_REST_Response([
            'created'    => count($created),
            'week_start' => $weekStart,
        ], 201);
    }

    /**
     * Capture the given week's slots as a new shift template.
     *
     * Body: week_start (Y-m-d), title (the template name), and an optional
     * include_members flag controlling whether each slot's assigned member is
     * written into the template.
     */
    public function createTemplateFromWeek(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $weekStart      = $this->sanitiseDate($request->get_param('week_start'));
        $title          = trim(sanitize_text_field((string) $request->get_param('title')));
        $includeMembers = (bool) $request->get_param('include_members');

        if ($weekStart === null) {
            return new WP_Error('trusted_invalid', __('A valid week_start is required.', 'trusted'), ['status' => 400]);
        }

        if ($title === '') {
            return new WP_Error('trusted_invalid', __('A template name is required.', 'trusted'), ['status' => 400]);
        }

        $weekStart  = $this->mondayOf($weekStart);
        $templateId = $this->applicator->createFromWeek($weekStart, $title, $includeMembers);

        if ($templateId <= 0) {
            return new WP_Error('trusted_failed', __('The template could not be created.', 'trusted'), ['status' => 500]);
        }

        return new WP_REST_Response([
            'id'    => $templateId,
            'title' => $title,
        ], 201);
    }

    // --- Helpers ------------------------------------------------------------

    private function sanitiseDate(mixed $value): ?string
    {
        return $this->isDate($value) ? (string) $value : null;
    }

    private function sanitiseTime(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        // 24:00 is allowed as an end-of-day marker. Otherwise accept 00:00–23:59,
        // working to the minute. An optional seconds component (some clients send
        // "HH:MM:SS") is accepted but dropped, always returning "H:i".
        if (
            preg_match('/^(24):(00)(?::00)?$/', $value, $m)
            || preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $value, $m)
        ) {
            return str_pad($m[1], 2, '0', STR_PAD_LEFT) . ':' . $m[2];
        }

        return null;
    }

    private function mondayOf(string $date): string
    {
        $dt  = new \DateTimeImmutable($date);
        $dow = (int) $dt->format('N'); // 1 (Mon) … 7 (Sun)

        return $dt->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
    }

    private function addDays(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date))->modify("+{$days} days")->format('Y-m-d');
    }
}
