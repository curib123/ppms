<?php

namespace App\Commands;

use App\Modules\Administration\PasswordPolicy;
use App\Modules\Administration\RoleService;
use App\Modules\Core\Transaction;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Shield\Entities\User;
use DomainException;
use Throwable;

final class CreateUser extends BaseCommand
{
    protected $group = 'PPMS';
    protected $name = 'ppm:user';
    protected $description = 'Provision an authorized account (password from PPMS_USER_PASSWORD).';
    protected $usage = 'ppm:user <email> <username> <role> [department-id]';

    public function run(array $params)
    {
        [$email, $username, $role] = array_pad($params, 3, '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^[A-Za-z0-9_.-]{3,30}$/D', $username)) {
            CLI::error('Provide a valid email and username.');
            return EXIT_ERROR;
        }
        try {
            $password = PasswordPolicy::validate(getenv('PPMS_USER_PASSWORD'));
        } catch (DomainException $error) {
            CLI::error('PPMS_USER_PASSWORD: ' . $error->getMessage());
            return EXIT_ERROR;
        }

        $db = db_connect();
        $department = (int) ($params[3] ?? 0);
        try {
            Transaction::run($db, function () use ($email, $username, $password, $role, $department, $db) {
                Transaction::graphLock($db);
                (new RoleService($db))->validateAssignments([$role], $department ? [$department] : []);
                if ($department && !$db->table('departments')->where(['id' => $department, 'active' => 1])->countAllResults()) {
                    throw new DomainException('Provide an active department ID.');
                }

                $users = auth()->getProvider();
                if ($users->findByCredentials(['email' => $email])) {
                    throw new DomainException('Email already registered.');
                }
                $newUser = new User([
                    'username' => $username,
                    'email' => $email,
                    'password' => $password,
                    'active' => 1,
                ]);
                if (!$users->save($newUser)) {
                    throw new DomainException('Account validation failed: ' . implode('; ', $users->errors()));
                }
                $user = $users->findById($users->getInsertID());
                $user->addGroup($role);
                $user->activate();
                if ($department) {
                    $db->table('department_members')->insert(['user_id' => $user->id, 'department_id' => $department]);
                }
                Transaction::audit($db, (int) $user->id, 'account.provision', (string) $user->id, [
                    'group' => $role,
                    'department_id' => $department ?: null,
                ]);
            });
            CLI::write('Account provisioned.', 'green');
            return EXIT_SUCCESS;
        } catch (Throwable $error) {
            CLI::error($error->getMessage());
            return EXIT_ERROR;
        }
    }
}
