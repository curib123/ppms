<?php

declare(strict_types=1);

namespace App\Modules\Production;

use App\Modules\Core\{Access, Conflict, Forbidden, Transaction, Values};
use App\Modules\Reporting\QueryService;
use Config\AuthGroups;
use DomainException;

final class ReviewWorkflowService
{
    public const ACTIONS = [
        'evaluated' => 'Evaluate',
        'checked' => 'Check',
        'reviewed' => 'Review',
        'approved' => 'Approve',
    ];

    public const MAX_STEPS = 20;

    public function __construct(private $db)
    {
    }

    public static function permission(string $action): string
    {
        return match ($action) {
            'evaluated' => 'ppm.evaluate',
            'checked' => 'ppm.check',
            'approved' => 'ppm.approve',
            default => 'ppm.review',
        };
    }

    public function editor(object $user, int $formVersion): array
    {
        $forms = array_column((new QueryService($this->db))->templates($user, false, AuthGroups::MANAGE_REVIEW_WORKFLOWS), null, 'id');
        if ($formVersion && !isset($forms[$formVersion])) {
            throw new Conflict('Select the current published revision of a form.');
        }
        $form = $forms[$formVersion] ?? null;
        $workflowId = $form ? $this->latestId($formVersion) : 0;
        return [
            'forms' => $forms,
            'form' => $form,
            'workflowId' => $workflowId,
            'steps' => $this->steps($workflowId),
            'reviewers' => $form ? $this->reviewers((int) $form['department_id']) : [],
        ];
    }

    public function save(object $user, int $formVersion, mixed $expected, mixed $steps): int
    {
        Access::require($user, AuthGroups::MANAGE_REVIEW_WORKFLOWS);
        $expected = filter_var($expected, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($expected === false || !is_array($steps) || !array_is_list($steps) || count($steps) > self::MAX_STEPS) {
            throw new DomainException('Invalid document review workflow.');
        }

        return Transaction::run($this->db, function () use ($user, $formVersion, $expected, $steps) {
            Transaction::graphLock($this->db);
            $forms = array_column((new QueryService($this->db))->templates($user, false, AuthGroups::MANAGE_REVIEW_WORKFLOWS), null, 'id');
            if (!isset($forms[$formVersion])) {
                throw new Conflict('This form revision is no longer current. Choose the latest published revision.');
            }
            if ($this->latestId($formVersion) !== $expected) {
                throw new Conflict('This workflow changed. Reload it before saving.');
            }

            $eligible = $steps ? $this->reviewers((int) $forms[$formVersion]['department_id']) : [];
            $assignments = [];
            foreach ($steps as $index => $step) {
                $action = is_array($step) ? ($step['action'] ?? null) : null;
                $reviewer = filter_var($step['reviewer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!is_string($action) || !isset(self::ACTIONS[$action]) || !in_array($action, $eligible[$reviewer]['actions'] ?? [], true)) {
                    throw new DomainException('Step ' . ($index + 1) . ' needs an active reviewer with permission for that action and department.');
                }
                $assignments[] = ['action' => $action, 'reviewer_id' => $reviewer];
            }

            $current = array_map(static fn (array $step): array => [
                'action' => $step['action'],
                'reviewer_id' => (int) $step['reviewer_id'],
            ], $this->steps($expected));
            if ($assignments === $current) {
                return $expected;
            }
            return $this->write($formVersion, (int) $user->id, $assignments);
        });
    }

    /** Called inside the form publication transaction. */
    public function inherit(int $templateId, int $formVersion, int $actor): void
    {
        $previous = $this->db->table('form_versions')->select('id')
            ->where(['template_id' => $templateId, 'status' => 'published'])
            ->where('id !=', $formVersion)->orderBy('revision', 'DESC')->get(1)->getRowArray();
        if ($previous) {
            $workflowId = $this->latestId((int) $previous['id']);
        } else {
            // A workflow version identifies a formerly published revision, even if its steps were cleared.
            $archived = $this->db->table('form_versions v')->select('w.id')
                ->join('form_review_workflows w', 'w.form_version_id=v.id')
                ->where(['v.template_id' => $templateId, 'v.status' => 'archived'])
                ->orderBy('v.revision', 'DESC')->orderBy('w.id', 'DESC')->get(1)->getRowArray();
            $workflowId = (int) ($archived['id'] ?? 0);
        }
        $steps = $this->steps($workflowId);
        if ($steps) {
            $this->write($formVersion, $actor, $steps);
        }
    }

    public function state(object $user, array $record): ?array
    {
        if ($record['status'] !== 'submitted' || $record['reversed_at'] !== null) {
            return null;
        }
        $key = ['record_id' => $record['id'], 'record_version' => $record['version']];
        $run = $this->db->table('record_review_workflows')->where($key)->get()->getRowArray();
        $workflowId = (int) ($run['workflow_id'] ?? $this->latestId((int) $record['form_version_id']));
        if (!$workflowId || (!$run && $this->db->table('review_actions')->where($key)->countAllResults())) {
            return null;
        }
        $steps = $this->steps($workflowId);
        if (!$steps) {
            return null;
        }
        $position = (int) ($run['position'] ?? 1);
        $status = $run['status'] ?? 'pending';
        if ($run) {
            $reassigned = $this->db->table('record_review_assignments a')
                ->select("a.position, a.reviewer_id, COALESCE(u.username, CONCAT('User ', a.reviewer_id)) AS reviewer_name", false)
                ->join('users u', 'u.id=a.reviewer_id', 'left')
                ->where(['a.record_id' => $record['id'], 'a.record_version' => $record['version']])
                ->get()->getResultArray();
            foreach ($reassigned as $assignment) {
                $index = (int) $assignment['position'] - 1;
                $steps[$index]['reviewer_id'] = $assignment['reviewer_id'];
                $steps[$index]['reviewer_name'] = $assignment['reviewer_name'];
            }
        }
        $step = $steps[$position - 1];
        return [
            'id' => $workflowId,
            'position' => $position,
            'status' => $status,
            'steps' => $steps,
            'can_act' => $status === 'pending' && (int) $step['reviewer_id'] === (int) $user->id
                && Access::allowsInScope($user, Access::assignedDepartment($this->db, $user, (int) $record['department_id']),
                    'ppm.review', self::permission($step['action'])),
        ];
    }

    public function replacements(object $user, array $record, array $state, bool $assigned): array
    {
        if ($state['status'] !== 'pending' || !Access::allowsInScope($user, $assigned, AuthGroups::MANAGE_REVIEW_WORKFLOWS)) {
            return [];
        }
        $step = $state['steps'][$state['position'] - 1];
        return array_filter($this->reviewers((int) $record['department_id']), static fn (array $reviewer): bool =>
            $reviewer['id'] !== (int) $step['reviewer_id'] && in_array($step['action'], $reviewer['actions'], true));
    }

    public function reassign(object $user, string $id, array $data): void
    {
        Access::require($user, AuthGroups::MANAGE_REVIEW_WORKFLOWS);
        $reason = Values::text($data['reason'] ?? null, 500);
        Transaction::run($this->db, function () use ($user, $id, $data, $reason): void {
            Transaction::graphLock($this->db);
            $record = (new RecordService($this->db))->get($user, $id);
            $department = (int) $record['department_id'];
            Access::department($this->db, $user, $department, AuthGroups::MANAGE_REVIEW_WORKFLOWS);
            $state = $this->state($user, $record);
            if (!$state || $state['status'] !== 'pending'
                || filter_var($data['version'] ?? null, FILTER_VALIDATE_INT) !== (int) $record['version']
                || filter_var($data['workflow_id'] ?? null, FILTER_VALIDATE_INT) !== $state['id']
                || filter_var($data['workflow_step'] ?? null, FILTER_VALIDATE_INT) !== $state['position']) {
                throw new Conflict('The review step changed. Reload before reassigning it.');
            }
            $current = (int) $state['steps'][$state['position'] - 1]['reviewer_id'];
            if (filter_var($data['current_reviewer_id'] ?? null, FILTER_VALIDATE_INT) !== $current) {
                throw new Conflict('The assigned reviewer changed. Reload before reassigning this step.');
            }
            $reviewer = filter_var($data['reviewer_id'] ?? null, FILTER_VALIDATE_INT);
            if (!isset($this->replacements($user, $record, $state, Access::assignedDepartment($this->db, $user, $department))[$reviewer])) {
                throw new DomainException('Choose an eligible replacement reviewer for the current step.');
            }

            $key = ['record_id' => $id, 'record_version' => $record['version']];
            if (!$this->db->table('record_review_workflows')->where($key)->countAllResults()) {
                $this->db->table('record_review_workflows')->insert($key + [
                    'workflow_id' => $state['id'], 'position' => $state['position'], 'status' => 'pending',
                ]);
            }
            $stepKey = $key + ['position' => $state['position']];
            if ($this->db->table('record_review_assignments')->where($stepKey)->countAllResults()) {
                $this->db->table('record_review_assignments')->where($stepKey)->update(['reviewer_id' => $reviewer]);
            } else {
                $this->db->table('record_review_assignments')->insert($stepKey + ['reviewer_id' => $reviewer]);
            }
            Transaction::audit($this->db, (int) $user->id, 'review.reassign', $id, [
                'record_version' => (int) $record['version'],
                'workflow_id' => $state['id'],
                'workflow_step' => $state['position'],
                'previous_reviewer_id' => $current,
                'reviewer_id' => $reviewer,
                'reason' => $reason,
            ]);
        });
    }

    /** Validates and advances an assigned review inside the review transaction. */
    public function advance(array $record, array $state, string $action, array $data): void
    {
        if ($state['status'] !== 'pending') {
            throw new Conflict('This review is complete or has been returned for correction.');
        }
        if (!$state['can_act']) {
            throw new Forbidden('Only the assigned reviewer can act on this step.');
        }
        $id = filter_var($data['workflow_id'] ?? null, FILTER_VALIDATE_INT);
        $position = filter_var($data['workflow_step'] ?? null, FILTER_VALIDATE_INT);
        if ($id !== $state['id'] || $position !== $state['position']) {
            throw new Conflict('The review step changed. Reload the record before continuing.');
        }
        if ($action !== $state['steps'][$position - 1]['action'] && $action !== 'correction_requested') {
            throw new DomainException('Choose the action assigned to this step or request correction.');
        }
        $isLast = $position === count($state['steps']);
        $key = ['record_id' => $record['id'], 'record_version' => $record['version']];
        $progress = [
            'workflow_id' => $id,
            'position' => $action === 'correction_requested' || $isLast ? $position : $position + 1,
            'status' => $action === 'correction_requested' ? 'correction_requested' : ($isLast ? 'completed' : 'pending'),
        ];
        if ($this->db->table('record_review_workflows')->where($key)->countAllResults()) {
            $this->db->table('record_review_workflows')->where($key)->update($progress);
        } else {
            $this->db->table('record_review_workflows')->insert($key + $progress);
        }
    }

    private function latestId(int $formVersion): int
    {
        return (int) ($this->db->table('form_review_workflows')->selectMax('id')
            ->where('form_version_id', $formVersion)->get()->getRowArray()['id'] ?? 0);
    }

    private function steps(int $workflowId): array
    {
        if (!$workflowId) {
            return [];
        }
        return $this->db->table('form_review_steps s')
            ->select("s.position, s.action, s.reviewer_id, COALESCE(u.username, CONCAT('User ', s.reviewer_id)) AS reviewer_name", false)
            ->join('users u', 'u.id = s.reviewer_id', 'left')
            ->where('s.workflow_id', $workflowId)->orderBy('s.position')->get()->getResultArray();
    }

    private function reviewers(int $department): array
    {
        $members = array_column($this->db->table('department_members')->select('user_id')
            ->where('department_id', $department)->get()->getResultArray(), 'user_id', 'user_id');
        $users = auth()->getProvider()->where('active', 1)->orderBy('username')->findAll();
        $reviewers = [];
        foreach ($users as $user) {
            $assigned = isset($members[$user->id]);
            if (!Access::allowsInScope($user, $assigned, 'ppm.read', 'ppm.review')) {
                continue;
            }
            $actions = array_keys(array_filter(self::ACTIONS, static fn (string $action): bool =>
                Access::allowsInScope($user, $assigned, self::permission($action)), ARRAY_FILTER_USE_KEY));
            $reviewers[$user->id] = ['id' => (int) $user->id, 'name' => $user->username, 'actions' => $actions];
        }
        return $reviewers;
    }

    private function write(int $formVersion, int $actor, array $assignments): int
    {
        $this->db->table('form_review_workflows')->insert(['form_version_id' => $formVersion, 'created_by' => $actor]);
        $id = (int) $this->db->insertID();
        foreach ($assignments as $index => $step) {
            $this->db->table('form_review_steps')->insert([
                'workflow_id' => $id,
                'position' => $index + 1,
                'action' => $step['action'],
                'reviewer_id' => $step['reviewer_id'],
            ]);
        }
        Transaction::audit($this->db, $actor, 'review.workflow.save', (string) $formVersion, [
            'workflow_id' => $id,
            'steps' => count($assignments),
        ]);
        return $id;
    }
}
