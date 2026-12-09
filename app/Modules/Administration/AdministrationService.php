<?php
declare(strict_types=1);
namespace App\Modules\Administration;

use App\Modules\Core\{Access,Conflict,Forbidden,Transaction,Values};
use CodeIgniter\Shield\Entities\User;
use Config\AuthGroups;
use DomainException;

final class AdministrationService
{
    public const MASTER_TYPES=['materials','suppliers','equipment','departments','customers','storage_locations'];
    public function __construct(private $db) {}

    public function createUser(object $actor, array $data): array
    {
        Access::administrator($actor);
        $clean = $this->accountInput($data, true);
        return Transaction::run($this->db, function () use ($actor, $clean) {
            Transaction::graphLock($this->db);
            $this->checkAccountReferences($clean);
            $users = auth()->getProvider();
            if ($users->findByCredentials(['email' => $clean['email']]) || $users->where('username', $clean['username'])->first()) {
                throw new Conflict('The email address or username is already in use.');
            }
            $account = new User([
                'username' => $clean['username'],
                'email' => $clean['email'],
                'password' => $clean['password'],
                'active' => $clean['enabled'] ? 1 : 0,
                'status' => $clean['enabled'] ? null : 'banned',
                'status_message' => $clean['enabled'] ? null : 'Account disabled by an administrator.',
            ]);
            if (!$users->save($account)) {
                throw new DomainException('Account details failed validation.');
            }
            $id = (int) $users->getInsertID();
            $account = $users->findById($id);
            $account->syncGroups(...$clean['groups']);
            $this->memberships($id, $clean['department_ids']);
            $this->db->table('account_versions')->insert(['user_id' => $id, 'version' => 1]);
            Transaction::audit($this->db, (int) $actor->id, 'account.create', (string) $id, $this->accountAudit($clean, false));
            return ['id' => $id, 'version' => 1];
        });
    }

    public function updateUser(object $actor, int $id, array $data): array
    {
        Access::administrator($actor);
        $clean = $this->accountInput($data, false);
        $version = (int) ($data['version'] ?? 0);
        $reason = Values::text($data['reason'] ?? null, 500);
        return Transaction::run($this->db, function () use ($actor, $id, $clean, $version, $reason) {
            Transaction::graphLock($this->db);
            $this->checkAccountReferences($clean);
            $users = auth()->getProvider();
            $account = $users->findById($id);
            if (!$account) {
                throw new DomainException('Account not found.');
            }
            $saved = $this->db->table('account_versions')->where('user_id', $id)->get()->getRowArray();
            $current = (int) ($saved['version'] ?? 1);
            if ($version !== $current) {
                throw new Conflict('This account changed. Reload before saving.');
            }
            $emailOwner = $users->findByCredentials(['email' => $clean['email']]);
            $nameOwner = $users->where('username', $clean['username'])->first();
            if (($emailOwner && (int) $emailOwner->id !== $id) || ($nameOwner && (int) $nameOwner->id !== $id)) {
                throw new Conflict('The email address or username is already in use.');
            }
            $willAdmin = $clean['enabled'] && in_array(AuthGroups::ADMIN_ROLE, $clean['groups'], true);
            if ((int) $actor->id === $id && !$willAdmin) {
                throw new Conflict('Keep your own administrator access. Ask another administrator to change your role or disable this account.');
            }
            if ($account->inGroup(AuthGroups::ADMIN_ROLE) && !$willAdmin && $this->otherActiveAdministrators($id) === 0) {
                throw new Conflict('At least one active administrator must remain.');
            }
            // A legacy bcrypt credential can also match a shorter supplied prefix.
            $resetPassword = $clean['password'] !== '';
            if ($resetPassword && service('passwords')->verify($clean['password'], (string) $account->password_hash)) {
                throw new DomainException('The new password matches the current password. Choose a different password, or leave it blank to keep the current password.');
            }
            $oldGroups = $account->getGroups();
            sort($oldGroups);
            $oldDepartments = $this->departmentIds($id);
            $account->username = $clean['username'];
            $account->email = $clean['email'];
            $account->active = $clean['enabled'];
            // Shield activation may be optional; the ban flag guarantees disabled accounts cannot authenticate.
            $account->status = $clean['enabled'] ? null : 'banned';
            $account->status_message = $clean['enabled'] ? null : 'Account disabled by an administrator.';
            if ($resetPassword) {
                $account->password = $clean['password'];
            }
            if (!$users->save($account)) {
                throw new DomainException('Account details failed validation.');
            }
            $account->syncGroups(...$clean['groups']);
            $this->memberships($id, $clean['department_ids']);
            if (!$clean['enabled'] || $resetPassword || $oldGroups !== $clean['groups'] || $oldDepartments !== $clean['department_ids']) {
                $account->revokeAllAccessTokens();
            }
            if ($saved) {
                $this->db->table('account_versions')->where('user_id', $id)->update(['version' => $current + 1]);
            } else {
                $this->db->table('account_versions')->insert(['user_id' => $id, 'version' => $current + 1]);
            }
            $audit = $this->accountAudit($clean, $resetPassword) + ['reason' => $reason, 'version' => $current + 1];
            Transaction::audit($this->db, (int) $actor->id, 'account.update', (string) $id, $audit);
            return ['id' => $id, 'version' => $current + 1];
        });
    }

    private function accountInput(array $data, bool $creating): array
    {
        $username = Values::text($data['username'] ?? null, 30);
        if (!preg_match('/^[A-Za-z0-9_.-]{3,30}$/D', $username)) {
            throw new DomainException('Use 3–30 letters, numbers, dots, dashes or underscores for the username.');
        }
        $email = Values::text($data['email'] ?? null, 254);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Enter a valid email address.');
        }
        $password = PasswordPolicy::validate($data['password'] ?? '', !$creating);
        $groups = $data['groups'] ?? [];
        if (!is_array($groups) || !array_is_list($groups) || !$groups) {
            throw new DomainException('Select at least one role.');
        }
        foreach ($groups as $group) {
            if (!is_string($group) || !preg_match(RoleService::CODE_PATTERN, $group)) {
                throw new DomainException('Unknown role.');
            }
        }
        $groups = array_values(array_unique($groups));
        sort($groups);

        $departments = $data['department_ids'] ?? [];
        if (!is_array($departments) || !array_is_list($departments) || count($departments) > 100) {
            throw new DomainException('Invalid departments.');
        }
        foreach ($departments as $value) {
            if (!is_scalar($value) || !ctype_digit((string) $value) || (int) $value < 1) {
                throw new DomainException('Invalid department.');
            }
        }
        $departments = array_values(array_unique(array_map('intval', $departments)));
        sort($departments);
        $enabled = $data['enabled'] ?? false;
        if (!in_array($enabled, [true, false, 0, 1, '0', '1'], true)) {
            throw new DomainException('Invalid account state.');
        }
        return [
            'username' => $username,
            'email' => $email,
            'password' => $password,
            'groups' => $groups,
            'department_ids' => $departments,
            'enabled' => in_array($enabled, [true, 1, '1'], true),
        ];
    }

    private function checkAccountReferences(array $data): void
    {
        (new RoleService($this->db))->validateAssignments($data['groups'], $data['department_ids']);
        foreach ($data['department_ids'] as $id) {
            if (!$this->db->table('departments')->where(['id' => $id, 'active' => 1])->countAllResults()) {
                throw new DomainException('Select active departments.');
            }
        }
    }

    private function departmentIds(int $id): array
    {
        $rows = $this->db->table('department_members')->where('user_id', $id)->orderBy('department_id')->get()->getResultArray();
        return array_map('intval', array_column($rows, 'department_id'));
    }

    private function memberships(int $id, array $departments): void
    {
        $this->db->table('department_members')->where('user_id', $id)->delete();
        foreach ($departments as $department) {
            $this->db->table('department_members')->insert(['user_id' => $id, 'department_id' => $department]);
        }
    }

    private function accountAudit(array $data, bool $passwordChanged): array
    {
        return [
            'username' => $data['username'],
            'groups' => $data['groups'],
            'department_ids' => $data['department_ids'],
            'enabled' => $data['enabled'],
            'password_changed' => $passwordChanged,
        ];
    }

    private function otherActiveAdministrators(int $except): int
    {
        $tables = config('Auth')->tables;
        return $this->db->table($tables['users'] . ' u')
            ->join($tables['groups_users'] . ' g', 'g.user_id = u.id')
            ->where(['g.group' => AuthGroups::ADMIN_ROLE, 'u.active' => 1, 'u.deleted_at' => null])
            ->where('u.id !=', $except)
            ->groupStart()->where('u.status', null)->orWhere('u.status !=', 'banned')->groupEnd()
            ->countAllResults();
    }

    public function account(object $actor, int $id): array
    {
        Access::administrator($actor);
        $account = auth()->getProvider()->findById($id);
        if (!$account) {
            throw new DomainException('Account not found.');
        }
        $version = $this->db->table('account_versions')->where('user_id', $id)->get()->getRowArray();
        return [
            'id' => $account->id,
            'username' => $account->username,
            'email' => $account->email,
            'enabled' => (bool) $account->active && !$account->isBanned(),
            'groups' => $account->getGroups(),
            'department_ids' => $this->departmentIds($id),
            'version' => (int) ($version['version'] ?? 1),
        ];
    }

    public function userGrid(object $actor, array $params): array
    {
        Access::administrator($actor);
        $tables = config('Auth')->tables;
        $query = $this->db->table($tables['users'] . ' u')
            ->select('u.id,u.username,u.active,u.status,u.created_at,i.secret AS email')
            ->join($tables['identities'] . ' i', "i.user_id=u.id AND i.type='email_password'", 'left')
            ->where('u.deleted_at', null);
        $total = (clone $query)->countAllResults();
        $term = $params['search']['value'] ?? '';
        if (is_string($term) && $term !== '') {
            $term = mb_substr($term, 0, 100);
            $query->groupStart()->like('u.username', $term)->orLike('i.secret', $term)->groupEnd();
        }
        $state = $params['state'] ?? '';
        if ($state === 'active') {
            $query->where('u.active', 1)->groupStart()->where('u.status', null)->orWhere('u.status !=', 'banned')->groupEnd();
        } elseif ($state === 'disabled') {
            $query->groupStart()->where('u.active', 0)->orWhere('u.status', 'banned')->groupEnd();
        }

        $filtered = (clone $query)->countAllResults();
        $length = min(100, max(1, (int) ($params['length'] ?? 25)));
        $offset = max(0, (int) ($params['start'] ?? 0));
        $rows = $query->orderBy('u.username')->limit($length, $offset)->get()->getResultArray();
        if ($rows) {
            $ids = array_column($rows, 'id');
            $groups = [];
            $departments = [];
            $memberships = $this->db->table($tables['groups_users'])->whereIn('user_id', $ids)->get()->getResultArray();
            foreach ($memberships as $membership) {
                $groups[$membership['user_id']][] = $membership['group'];
            }
            $assignedDepartments = $this->db->table('department_members m')
                ->select('m.user_id,d.name')->join('departments d', 'd.id = m.department_id')
                ->whereIn('m.user_id', $ids)->get()->getResultArray();
            foreach ($assignedDepartments as $department) {
                $departments[$department['user_id']][] = $department['name'];
            }
            $titles = array_map(static fn ($role) => $role['title'], setting('AuthGroups.groups'));
            foreach ($rows as &$row) {
                $row['groups'] = $groups[$row['id']] ?? [];
                $row['role_titles'] = array_map(static fn ($group) => $titles[$group] ?? $group, $row['groups']);
                $row['departments'] = $departments[$row['id']] ?? [];
                $row['enabled'] = (bool) $row['active'] && $row['status'] !== 'banned';
            }
            unset($row);
        }
        return [
            'draw' => max(0, (int) ($params['draw'] ?? 0)),
            'recordsTotal' => $total,
            'recordsFiltered' => $filtered,
            'data' => $rows,
        ];
    }

    public function masterGrid(object $actor,string $type,array $params): array
    {
        Access::require($actor,'ppm.configure'); $this->masterType($type);
        $q=$this->db->table($type); $total=(clone $q)->countAllResults();
        $term=$params['search']['value']??'';
        if (is_string($term) && $term!=='') $q->groupStart()->like('code',mb_substr($term,0,100))->orLike('name',mb_substr($term,0,100))->groupEnd();
        if (in_array($params['state']??'',['active','archived'],true)) $q->where('active',$params['state']==='active'?1:0);
        $filtered=(clone $q)->countAllResults();
        return ['draw'=>max(0,(int)($params['draw']??0)),'recordsTotal'=>$total,'recordsFiltered'=>$filtered,'data'=>$q->orderBy('name')->limit(min(100,max(1,(int)($params['length']??25))),max(0,(int)($params['start']??0)))->get()->getResultArray()];
    }

    public function master(object $actor,string $type,int $id): array
    {
        Access::require($actor,'ppm.configure'); $this->masterType($type);
        return $this->db->table($type)->where('id',$id)->get()->getRowArray()??throw new DomainException('Master record not found.');
    }

    public function updateMaster(object $actor,string $type,int $id,array $data): array
    {
        Access::require($actor,'ppm.configure'); $this->masterType($type);
        $name=Values::text($data['name']??null,$type==='departments'?150:180);
        $reason=Values::text($data['reason']??null,500);
        $enabled=$data['active']??false;
        if (!in_array($enabled,[true,false,0,1,'0','1'],true)) throw new DomainException('Invalid master record state.');
        $enabled=in_array($enabled,[true,1,'1'],true); $version=(int)($data['version']??0);
        return Transaction::run($this->db,function()use($actor,$type,$id,$data,$name,$reason,$enabled,$version){
            Transaction::graphLock($this->db);
            $old=$this->master($actor,$type,$id);
            if ((int)$old['version']!==$version) throw new Conflict('This master record changed. Reload before saving.');
            if ($type==='storage_locations' && !$enabled) {
                if ($id===1) throw new Conflict('The default storage location must remain active.');
                if ($this->db->table('location_balances')->where('location_id',$id)->where('quantity >',0)->countAllResults()) throw new Conflict('Material is still recorded at this location, so it cannot be archived.');
            }
            if ($type==='departments' && !$enabled && $this->db->table('department_members')->where('department_id',$id)->countAllResults()) throw new Conflict('Reassign the department’s personnel before archiving it.');
            if ($type==='departments' && !$enabled && $this->db->table('form_templates t')->join('form_versions v','v.template_id=t.id')->where(['t.department_id'=>$id,'v.status'=>'published'])->countAllResults()) throw new Conflict('Archive the department’s published form revisions before archiving it.');
            $update=['name'=>$name,'active'=>$enabled,'version'=>$version+1];
            if ($type==='materials') {
                // Codes and stock units are identities: correcting them must never reinterpret historical quantities.
                if (isset($data['unit']) && $data['unit']!==$old['unit']) throw new Conflict('A material stock unit is immutable. Create a new material for a different unit.');
            }
            $this->db->table($type)->where('id',$id)->update($update);
            Transaction::audit($this->db,(int)$actor->id,'master.update',"$type:$id",['before'=>array_intersect_key($old,$update),'after'=>$update,'reason'=>$reason]);
            return ['id'=>$id,'version'=>$version+1];
        });
    }

    private function masterType(string $type): void
    {
        if (!in_array($type,self::MASTER_TYPES,true)) throw new DomainException('Unknown master-data type.');
    }

    public function overview(object $actor, array $params = []): array
    {
        $canManageAccounts = $actor->can('ppm.manage') && $actor->inGroup(AuthGroups::ADMIN_ROLE);
        $canConfigure = $actor->can('ppm.configure');
        if (!$canManageAccounts && !$canConfigure) {
            throw new Forbidden('Administration access denied.');
        }
        Access::require($actor, 'ppm.read');

        $masterRequested = !empty($params['type']) || !empty($params['master']);
        $showPeople = !empty($params['user']) || ($canManageAccounts && !$masterRequested);
        $data = [
            'canManageAccounts' => $canManageAccounts,
            'canConfigure' => $canConfigure,
            'showPeople' => $showPeople,
        ];
        if ($showPeople) {
            Access::administrator($actor);
            return $data + [
                'roles' => setting('AuthGroups.groups'),
                'defaultRole' => setting('AuthGroups.defaultGroup'),
                'departments' => $this->db->table('departments')->where('active', 1)->orderBy('name')->get()->getResultArray(),
                'editingUser' => empty($params['user']) ? null : $this->account($actor, (int) $params['user']),
            ];
        }

        Access::require($actor, 'ppm.configure');
        $type = $params['type'] ?? 'materials';
        if (!is_string($type)) {
            throw new DomainException('Unknown master-data type.');
        }
        $this->masterType($type);
        return $data + [
            'masterType' => $type,
            'editingMaster' => empty($params['master']) ? null : $this->master($actor, $type, (int) $params['master']),
        ];
    }
}
