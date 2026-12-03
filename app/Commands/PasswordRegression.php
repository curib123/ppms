<?php
declare(strict_types=1);
namespace App\Commands;

use App\Modules\Administration\{AdministrationService,PasswordPolicy};
use CodeIgniter\CLI\{BaseCommand,CLI};
use CodeIgniter\Shield\Entities\User;

final class PasswordRegression extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:password-regression';
    protected $description='Verify password byte boundaries, legacy login compatibility, resets and CLI provisioning using Shield.';

    private function check(bool $ok,string $message): void
    {
        if(!$ok)throw new \RuntimeException($message);
    }

    private function rejects(callable $operation,string $message,?string $reason=null): void
    {
        try{$operation();}catch(\DomainException $error){
            if($reason!==null)$this->check(str_contains($error->getMessage(),$reason),$message.': unexpected rejection message.');
            return;
        }
        throw new \RuntimeException($message);
    }

    private function provision(string $email,string $username,string $password): array
    {
        $environment=getenv();$environment['PPMS_USER_PASSWORD']=$password;$pipes=[];
        $process=proc_open([PHP_BINARY,ROOTPATH.'spark','ppm:user',$email,$username,'auditor'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,ROOTPATH,$environment);
        if(!is_resource($process))throw new \RuntimeException('Could not start the provisioning regression.');
        fclose($pipes[0]);$output=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);
        return ['status'=>proc_close($process),'output'=>$output];
    }

    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test') || getenv('PPMS_INTEGRATION_TEST')!=='1'){
            CLI::error('Use a disposable ppms_test* database and PPMS_INTEGRATION_TEST=1.');return EXIT_ERROR;
        }
        try{
            $maximum=PasswordPolicy::maximumBytes();
            $this->check($maximum===(config('Auth')->hashAlgorithm===PASSWORD_BCRYPT?72:256),'Password limit does not match the configured hasher.');
            $ascii='P'.str_repeat('a',$maximum-2).'!';$unicode=str_repeat('é',intdiv($maximum,2));
            $this->check(strlen($ascii)===$maximum && strlen($unicode)===$maximum,'Password boundary fixtures have the wrong byte length.');
            foreach([$ascii,$unicode,str_repeat('a',PasswordPolicy::MIN_BYTES)] as $valid)$this->check(PasswordPolicy::validate($valid)===$valid,'The policy changed or rejected a valid password.');
            foreach([$ascii.'x',$unicode.'x',str_repeat('a',PasswordPolicy::MIN_BYTES-1),'',null,[],"invalid\0password",str_repeat("\xff",12)] as $invalid)$this->rejects(fn()=>PasswordPolicy::validate($invalid),'The policy accepted an unsafe new password.');
            $this->check(PasswordPolicy::validate('',true)==='','An unchanged optional password was rejected.');
            $this->rejects(fn()=>PasswordPolicy::validate($ascii.'x',true),'An optional nonempty password bypassed the limit.');
            // The byte ceiling follows the configured algorithm rather than hardcoding
            // bcrypt restrictions for an explicitly configured non-bcrypt hasher.
            $authConfig=config('Auth');$originalAlgorithm=$authConfig->hashAlgorithm;
            try{
                $authConfig->hashAlgorithm='argon2id';
                $this->check(PasswordPolicy::maximumBytes()===256 && PasswordPolicy::validate(str_repeat('x',256))===str_repeat('x',256),'Non-bcrypt policy limit is incorrect.');
                $this->rejects(fn()=>PasswordPolicy::validate(str_repeat('x',257)),'Non-bcrypt provisioning exceeded the application limit.');
            }finally{$authConfig->hashAlgorithm=$originalAlgorithm;}

            $prefix='pw_'.bin2hex(random_bytes(4));$users=auth()->getProvider();
            if(!$users->save(new User(['username'=>$prefix.'_admin','email'=>$prefix.'_admin@example.test','password'=>'PPMS-Password-Test-2026!','active'=>1])))throw new \RuntimeException('Could not create the password regression administrator.');
            $admin=$users->findById($users->getInsertID());$admin->addGroup('admin');$administration=new AdministrationService($db);
            $payload=fn(string $suffix,string $password)=>['username'=>$prefix.'_'.$suffix,'email'=>$prefix.'_'.$suffix.'@example.test','password'=>$password,'groups'=>['auditor'],'department_ids'=>[],'enabled'=>true];
            $authenticator=auth('session')->getAuthenticator();
            $authenticates=fn(string $email,string $password):bool=>$authenticator->check(['email'=>$email,'password'=>$password])->isOK();
            foreach(['ascii'=>$ascii,'unicode'=>$unicode] as $suffix=>$password){
                $input=$payload($suffix,$password);$created=$administration->createUser($admin,$input);
                $this->check($created['id']>0 && $authenticates($input['email'],$password),'A valid boundary password did not authenticate through Shield.');
            }
            foreach(['ascii_over'=>$ascii.'x','unicode_over'=>$unicode.'x'] as $suffix=>$password){
                $input=$payload($suffix,$password);
                $this->rejects(fn()=>$administration->createUser($admin,$input),'Account creation accepted a password beyond the safe byte limit.');
                $this->check($users->findByCredentials(['email'=>$input['email']])===null,'Rejected account creation left an account behind.');
            }

            // Simulate a credential stored before the new provisioning policy. The
            // login path must remain compatible until an accepted reset replaces it.
            $legacy=$payload('legacy',$ascii.'-legacy');
            $users->save(new User(['username'=>$legacy['username'],'email'=>$legacy['email'],'password'=>$legacy['password'],'active'=>1]));
            $legacyUser=$users->findById($users->getInsertID());$legacyUser->addGroup('auditor');$legacyId=(int)$legacyUser->id;
            $this->check($authenticates($legacy['email'],$legacy['password']),'Existing long credentials stopped authenticating.');
            $legacyUser->generateAccessToken('password-regression');
            $beforeHash=$users->findById($legacyId)->password_hash;
            $beforeAccount=$administration->account($admin,$legacyId);$beforeVersion=$beforeAccount['version'];
            $beforeAudit=$db->table('audit_logs')->where(['target'=>(string)$legacyId,'action'=>'account.update'])->countAllResults();
            $reset=array_replace($legacy,['password'=>$ascii.'-different-suffix','version'=>$beforeVersion,'reason'=>'Rejected long password reset regression.']);
            $this->rejects(fn()=>$administration->updateUser($admin,$legacyId,$reset),'A suffix-only reset beyond the hasher limit was accepted.');
            $unchanged=$users->findById($legacyId);
            $this->check($unchanged->password_hash===$beforeHash && $administration->account($admin,$legacyId)['version']===$beforeVersion,'Rejected reset changed the credential or account version.');
            $this->check(count($unchanged->accessTokens())===1 && $db->table('audit_logs')->where(['target'=>(string)$legacyId,'action'=>'account.update'])->countAllResults()===$beforeAudit,'Rejected reset changed access tokens or account history.');
            $this->check($authenticates($legacy['email'],$legacy['password']),'Rejected reset invalidated the existing credential.');
            if(config('Auth')->hashAlgorithm===PASSWORD_BCRYPT){
                // This value fits the new policy but still verifies against the
                // historical long credential. Reject the entire accompanying edit.
                $samePrefix=array_replace($reset,['password'=>$ascii,'username'=>$prefix.'_rejected','email'=>$prefix.'_rejected@example.test','groups'=>['qa'],'enabled'=>false]);
                $this->rejects(fn()=>$administration->updateUser($admin,$legacyId,$samePrefix),'A reset to the legacy 72-byte prefix was accepted.','matches the current password');
                $unchanged=$users->findById($legacyId);
                $this->check($unchanged->password_hash===$beforeHash && $administration->account($admin,$legacyId)===$beforeAccount,'Rejected equivalent reset changed the credential or account.');
                $this->check(count($unchanged->accessTokens())===1 && $db->table('audit_logs')->where(['target'=>(string)$legacyId,'action'=>'account.update'])->countAllResults()===$beforeAudit,'Rejected equivalent reset changed tokens or audit history.');
                $this->check($authenticates($legacy['email'],$legacy['password']),'Rejected equivalent reset invalidated the existing credential.');
            }
            $retained=$administration->updateUser($admin,$legacyId,array_replace($reset,['password'=>'','reason'=>'Keep the existing credential.']));
            $this->check($users->findById($legacyId)->password_hash===$beforeHash && $authenticates($legacy['email'],$legacy['password']),'An empty optional reset changed a legacy credential.');
            $replacement='R'.substr($ascii,1);
            $updated=$administration->updateUser($admin,$legacyId,array_replace($reset,['password'=>$replacement,'version'=>$retained['version'],'reason'=>'Replace the legacy credential with a valid distinct password.']));
            $this->check($updated['version']===$retained['version']+1 && !$authenticates($legacy['email'],$legacy['password']) && $authenticates($legacy['email'],$replacement),'Accepted password reset did not invalidate the old credential.');
            $this->check(count($users->findById($legacyId)->accessTokens())===0,'Accepted password reset did not revoke tokens.');
            $replacementHash=$users->findById($legacyId)->password_hash;
            $replacementAudit=$db->table('audit_logs')->where(['target'=>(string)$legacyId,'action'=>'account.update'])->countAllResults();
            $samePassword=array_replace($reset,['password'=>$replacement,'version'=>$updated['version']]);
            $this->rejects(fn()=>$administration->updateUser($admin,$legacyId,$samePassword),'An ordinary reset to the current password was accepted.','matches the current password');
            $this->check($users->findById($legacyId)->password_hash===$replacementHash && $administration->account($admin,$legacyId)['version']===$updated['version'] && $db->table('audit_logs')->where(['target'=>(string)$legacyId,'action'=>'account.update'])->countAllResults()===$replacementAudit,'Rejected ordinary equivalent reset changed the credential, version or audit history.');
            $unicodeReset=array_replace($reset,['password'=>$unicode.'x','version'=>$updated['version'],'reason'=>'Check the multibyte password reset boundary.']);
            $this->rejects(fn()=>$administration->updateUser($admin,$legacyId,$unicodeReset),'A multibyte reset exceeded the safe byte limit.');
            $this->check($users->findById($legacyId)->password_hash===$replacementHash && $administration->account($admin,$legacyId)['version']===$updated['version'],'Rejected multibyte reset changed the credential or version.');
            $unicodeUpdated=$administration->updateUser($admin,$legacyId,array_replace($unicodeReset,['password'=>$unicode]));
            $this->check($unicodeUpdated['version']===$updated['version']+1 && !$authenticates($legacy['email'],$replacement) && $authenticates($legacy['email'],$unicode),'A valid multibyte boundary reset did not replace the old credential.');

            // Run the real CLI command in child processes so it must use the same
            // policy as administration, including multibyte UTF-8 boundaries.
            foreach(['cli_ascii'=>$ascii,'cli_unicode'=>$unicode,'cli_over'=>$ascii.'x','cli_utf8_over'=>$unicode.'x'] as $suffix=>$password){
                $input=$payload($suffix,$password);$result=$this->provision($input['email'],$input['username'],$password);
                if(strlen($password)<=$maximum){
                    $this->check($result['status']===EXIT_SUCCESS && $authenticates($input['email'],$password),'CLI rejected a valid boundary password: '.$result['output']);
                }else{
                    $this->check($result['status']!==EXIT_SUCCESS && str_contains($result['output'],PasswordPolicy::message()),'CLI did not report the shared password policy.');
                    $this->check($users->findByCredentials(['email'=>$input['email']])===null,'CLI created an account after rejecting its password.');
                }
            }
            CLI::write('Password policy passed: configured byte limits, ASCII/UTF-8 boundaries, Shield authentication, rejected/accepted resets, legacy compatibility and CLI provisioning.','green');
            return EXIT_SUCCESS;
        }catch(\Throwable $error){
            CLI::error($error->getMessage());CLI::error($error->getTraceAsString());return EXIT_ERROR;
        }
    }
}
