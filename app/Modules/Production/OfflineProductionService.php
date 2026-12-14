<?php

declare(strict_types=1);

namespace App\Modules\Production;

use App\Modules\Core\{Access, Forbidden, Transaction, Values};
use App\Modules\Forms\Schema;
use App\Modules\Inventory\LotState;
use App\Modules\Reporting\QueryService;
use Config\AuthGroups;
use DomainException;

final class OfflineProductionService
{
    public function __construct(private $db)
    {
    }

    public function profile(object $user): string
    {
        Access::require($user, 'ppm.read');
        Access::require($user, 'ppm.submit');
        Access::require($user, AuthGroups::OFFLINE_PRODUCTION);
        // Both values are retained when the plant database is restored from a backup.
        return Values::fingerprint([(string) $user->id, (string) $user->created_at, 'ppms-offline-production']);
    }

    public function pack(object $user, bool $native = false): array
    {
        $owner = $this->profile($user);
        $queries = new QueryService($this->db);
        $records = new RecordService($this->db);
        $forms = [];
        foreach ($queries->templates($user, false, AuthGroups::OFFLINE_PRODUCTION) as $form) {
            $assigned = Access::assignedDepartment($this->db, $user, (int) $form['department_id']);
            if (!Access::allowsInScope($user, $assigned, 'ppm.submit')) {
                continue;
            }
            $template = $records->newDraftTemplate($user, (int) $form['id']);
            if ($native) {
                $forms[] = [
                    'id' => (int) $form['id'], 'title' => $form['title'],
                    'document_number' => $form['document_number'], 'revision' => (int) $form['revision'],
                    'header' => $template['schema']['header'], 'tables' => Schema::tables($template['schema']),
                ];
                continue;
            }
            $record = [
                'id' => '', 'user_id' => $user->id, 'version' => 0, 'status' => 'draft',
                'production_date' => LotState::today(), 'header' => [], 'rows' => [[]], 'summary' => [],
            ];
            $html = view('ppm/record', [
                'offlineWorksheet' => true, 'user' => $user, 'template' => $template, 'record' => $record,
                'assignedDepartment' => $assigned, 'references' => [], 'lots' => [], 'reviews' => [],
                'outputs' => [], 'consumed' => [], 'amendments' => [], 'reviewWorkflow' => null, 'reviewerReplacements' => [],
            ], ['saveData' => false]);
            $forms[] = ['id' => (int) $form['id'], 'label' => $form['document_number'] . ' · ' . $form['title'], 'html' => $html];
        }

        $lookups = [];
        foreach ($queries->references($user) as $type => $rows) {
            $lookups[$type] = array_map(static fn (array $row): array => [
                'value' => (string) $row['id'], 'label' => $row['name'] . (isset($row['code']) ? ' · ' . $row['code'] : ''),
            ], $rows);
        }
        $lots = $queries->lots($user)->select('m.id AS material_id')->where('l.retired_at', null)
            ->whereNotIn('l.quality_status', LotState::BLOCKED)->where('b.quantity >', 0)
            ->groupStart()->where('l.expires_on', null)->orWhere('l.expires_on >=', LotState::today())->groupEnd()
            ->orderBy('l.created_at', 'DESC')->limit(1000)->get()->getResultArray();
        $lookups['lots'] = array_map(static fn (array $lot): array => [
            'value' => $lot['id'], 'label' => $lot['code'] . ' · ' . $lot['material'] . ' · ' . $lot['quantity'] . ' ' . $lot['unit'],
            'materialId' => (string) $lot['material_id'], 'expiresOn' => $lot['expires_on'],
        ], $lots);

        return ['owner' => $owner, 'name' => $user->username, 'preparedAt' => time() * 1000, 'forms' => $forms, 'lookups' => $lookups];
    }

    public function replay(object $user, array $entry): array
    {
        $owner = $this->profile($user);
        if (!is_string($entry['owner'] ?? null) || !hash_equals($owner, $entry['owner'])) {
            throw new Forbidden('Sign in to the account that prepared these offline records.');
        }
        $record = $entry['record'] ?? null;
        if (!is_array($record) || ($record['version'] ?? null) !== 0 || !is_string($record['id'] ?? null)
            || !is_string($record['operation_id'] ?? null) || !is_string($entry['submit_operation_id'] ?? null)) {
            throw new DomainException('Invalid queued offline record.');
        }
        $id = Values::uuid($record['id']);
        $saveOperation = Values::uuid($record['operation_id']);
        $submitOperation = Values::uuid($entry['submit_operation_id']);
        if ($saveOperation === $submitOperation) {
            throw new DomainException('The offline save and submission need distinct operation IDs.');
        }

        return Transaction::run($this->db, function () use ($user, $record, $id, $submitOperation): array {
            Transaction::graphLock($this->db);
            $service = new RecordService($this->db);
            $template = $service->template($user, (int) ($record['form_version_id'] ?? 0));
            Access::department($this->db, $user, (int) $template['department_id'], AuthGroups::OFFLINE_PRODUCTION);
            // When posting fails, roll back the draft and its receipt together. An
            // uncertain response can safely be retried using the same two IDs.
            $draft = $service->saveDraft($user, $record);
            return $service->submit($user, $id, ['version' => $draft['version'], 'operation_id' => $submitOperation]);
        });
    }
}
