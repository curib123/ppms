<?php
namespace App\Commands;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Shield\Entities\User;
use App\Modules\Administration\PasswordPolicy;
use App\Modules\Core\Transaction;

final class CreateUser extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:user';
    protected $description='Provision an authorized account (password from PPMS_USER_PASSWORD).';
    protected $usage='ppm:user <email> <username> <group> [department-id]';
    public function run(array $params)
    {
        [$email,$username,$group]=array_pad($params,3,'');
        $password=getenv('PPMS_USER_PASSWORD');
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)||!preg_match('/^[A-Za-z0-9_.-]{3,30}$/D',$username)||!array_key_exists($group,config('AuthGroups')->groups)){
            CLI::error('Provide a valid email, username and group.');return EXIT_ERROR;
        }
        try{$password=PasswordPolicy::validate($password);}
        catch(\DomainException $error){CLI::error('PPMS_USER_PASSWORD: '.$error->getMessage());return EXIT_ERROR;}
        $db=db_connect();$department=isset($params[3])?(int)$params[3]:0;
        if($group==='personnel'&&(!$department||!$db->table('departments')->where('id',$department)->countAllResults())){CLI::error('Personnel require a valid department ID.');return EXIT_ERROR;}
        try{
            Transaction::run($db,function()use($email,$username,$password,$group,$department,$db){
                Transaction::graphLock($db);
                $users=auth()->getProvider();
                if($users->findByCredentials(['email'=>$email]))throw new \DomainException('Email already registered.');
                if(!$users->save(new User(['username'=>$username,'email'=>$email,'password'=>$password,'active'=>1])))throw new \DomainException('Account validation failed: '.implode('; ',$users->errors()));
                $user=$users->findById($users->getInsertID());
                $user->addGroup($group);$user->activate();
                if($department)$db->table('department_members')->insert(['user_id'=>$user->id,'department_id'=>$department]);
                Transaction::audit($db,(int)$user->id,'account.provision',(string)$user->id,['group'=>$group,'department_id'=>$department?:null]);
            });
            CLI::write('Account provisioned.','green');return EXIT_SUCCESS;
        }catch(\Throwable $e){CLI::error($e->getMessage());return EXIT_ERROR;}
    }
}
