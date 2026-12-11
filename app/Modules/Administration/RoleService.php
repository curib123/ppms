<?php

declare(strict_types=1);

namespace App\Modules\Administration;

use App\Modules\Core\Access;
use App\Modules\Core\Conflict;
use App\Modules\Core\Forbidden;
use App\Modules\Core\Transaction;
use App\Modules\Core\Values;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Shield\Authentication\Authenticators\AccessTokens;
use Config\AuthGroups;
use DomainException;

final class RoleService
{
    public const CODE_PATTERN = '/^[a-z][a-z0-9_]{1,49}$/D';

    public function __construct(private BaseConnection $db)
    {
    }

    public function catalog(): array
    {
        $roles = [];
        $rows = $this->db->table('access_roles')->orderBy('title')->orderBy('code')->get()->getResultArray();
        foreach ($rows as $row) {
            $roles[$row['code']] = $this->decode($row);
        }
        return $roles;
    }

    public function overview(object $actor, string $selected): array
    {
        Access::administrator($actor);
        $roles = $this->catalog();
        if ($selected !== '' && !isset($roles[$selected])) {
            throw new DomainException('Role not found.');
        }

        return [
            'roles' => $roles,
            'editingRole' => $roles[$selected] ?? null,
            'permissions' => $this->editablePermissions(),
        ];
    }

    public function save(object $actor, ?string $code, array $data): string
    {
        Access::administrator($actor);
        $editing = $code !== null;
        $code ??= $data['code'] ?? null;
        if (!is_string($code) || !preg_match(self::CODE_PATTERN, $code)) {
            throw new DomainException('Use a role key of 2–50 lowercase letters, digits or underscores, starting with a letter.');
        }
        if ($code === AuthGroups::ADMIN_ROLE) {
            throw new Conflict('The built-in administrator role is protected.');
        }

        $clean = $this->input($data);
        $version = filter_var($data['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        Transaction::run($this->db, function () use ($actor, $code, $version, $clean, $editing): void {
            Transaction::graphLock($this->db);
            $administrator = auth()->getProvider()->findById($actor->id);
            if (!$administrator?->active) {
                throw new Forbidden('Administrator access required.');
            }
            Access::administrator($administrator);

            $table = $this->db->table('access_roles');
            $row = $table->where('code', $code)->get()->getRowArray();
            $before = $row === null ? null : $this->decode($row);
            if ($editing && ($before === null || $version !== $before['version'])) {
                throw new Conflict('This role changed. Reload it before saving.');
            }
            if (!$editing && $before !== null) {
                throw new Conflict('This role key already exists.');
            }
            if ($before && $before['department_scope'] === 'all' && $clean['department_scope'] === 'assigned') {
                $this->requireMembersHaveDepartments($code);
            }

            $after = ['code' => $code, ...$clean, 'version' => ($before['version'] ?? 0) + 1];
            $stored = $after;
            $stored['permissions'] = Values::json($after['permissions']);
            if ($editing) {
                unset($stored['code']);
                $table->where('code', $code)->update($stored);
                if ($this->accessChanged($before, $after)) {
                    $this->revokeRoleAccess($code);
                }
            } else {
                $table->insert($stored);
            }

            Transaction::audit(
                $this->db,
                (int) $actor->id,
                $editing ? 'role.update' : 'role.create',
                $code,
                ['before' => $before, 'after' => $after]
            );
        });
        RoleSettings::clear();
        return $code;
    }

    /**
     * Run within the account transaction so a role's scope cannot change
     * while an account is being assigned to it.
     */
    public function validateAssignments(array $roles, array $departments): void
    {
        $scopes = $this->db->table('access_roles')
            ->select('department_scope')
            ->whereIn('code', $roles)
            ->get()
            ->getResultArray();
        if (count($scopes) !== count($roles)) {
            throw new DomainException('Unknown role.');
        }
        if (!$departments && in_array('assigned', array_column($scopes, 'department_scope'), true)) {
            throw new DomainException('Select at least one department for roles limited to assigned departments.');
        }
    }

    private function editablePermissions(): array
    {
        $permissions = config(AuthGroups::class)->permissions;
        unset($permissions['ppm.manage'], $permissions[AuthGroups::ALL_DEPARTMENTS]);
        return $permissions;
    }

    private function requireMembersHaveDepartments(string $code): void
    {
        $tables = config('Auth')->tables;
        $assigned = $this->db->table('department_members')->select('user_id');
        $unassigned = $this->db->table($tables['groups_users'] . ' g')
            ->join($tables['users'] . ' u', 'u.id=g.user_id')
            ->where('g.group', $code)->where('u.active', 1)->where('u.deleted_at', null)
            ->whereNotIn('g.user_id', $assigned)->countAllResults();
        if ($unassigned) {
            throw new Conflict('Assign a department to each active member before limiting this role to assigned departments.');
        }
    }

    private function input(array $data): array
    {
        $title = Values::text($data['title'] ?? null, 100);
        $description = $data['description'] ?? '';
        $scope = $data['department_scope'] ?? '';
        $permissions = $data['permissions'] ?? [];
        if (!is_string($description) || mb_strlen($description) > 500) {
            throw new DomainException('Use a description of up to 500 characters.');
        }
        if (!mb_check_encoding($title, 'UTF-8') || !mb_check_encoding($description, 'UTF-8')) {
            throw new DomainException('Use valid UTF-8 text for the role title and description.');
        }
        if (!in_array($scope, ['assigned', 'all'], true)) {
            throw new DomainException('Select a department scope.');
        }
        if (!is_array($permissions) || !array_is_list($permissions)) {
            throw new DomainException('Select permissions from the list.');
        }
        $allowed = $this->editablePermissions();
        foreach ($permissions as $permission) {
            if (!is_string($permission) || !isset($allowed[$permission])) {
                throw new DomainException('Select permissions from the list.');
            }
        }
        if ($scope === 'assigned' && array_intersect(AuthGroups::PLANT_WIDE_PERMISSIONS, $permissions)) {
            throw new DomainException('Plant-wide configuration and audit permissions require access to all departments.');
        }

        return [
            'title' => $title,
            'description' => trim($description),
            'department_scope' => $scope,
            'permissions' => array_values(array_intersect(array_keys($allowed), $permissions)),
        ];
    }

    private function decode(array $row): array
    {
        $row['permissions'] = Values::decode($row['permissions']);
        $row['version'] = (int) $row['version'];
        return $row;
    }

    private function accessChanged(array $before, array $after): bool
    {
        return $before['department_scope'] !== $after['department_scope']
            || array_diff($before['permissions'], $after['permissions']) !== []
            || array_diff($after['permissions'], $before['permissions']) !== [];
    }

    private function revokeRoleAccess(string $code): void
    {
        $tables = config('Auth')->tables;
        $groups = $this->db->protectIdentifiers($tables['groups_users'], true);
        $versions = $this->db->protectIdentifiers('account_versions', true);
        // Older accounts without a row are on version 1.
        $this->db->query(
            "INSERT INTO {$versions} (user_id, version)
             SELECT DISTINCT user_id, 2 FROM {$groups} WHERE `group` = ?
             ON DUPLICATE KEY UPDATE version = version + 1",
            [$code]
        );
        $assignedUsers = $this->db->table($tables['groups_users'])->select('user_id')->where('group', $code);
        $this->db->table($tables['identities'])
            ->where('type', AccessTokens::ID_TYPE_ACCESS_TOKEN)
            ->whereIn('user_id', $assignedUsers)
            ->delete();
    }
}
