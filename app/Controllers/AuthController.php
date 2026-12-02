<?php
namespace App\Controllers;

use CodeIgniter\I18n\Time;
final class AuthController extends BaseController
{
    public function login()
    {
        helper(['url','form']);
        $this->response->setHeader('Cache-Control','no-store');
        if(auth('session')->loggedIn())return redirect()->to(site_url('/'));
        return view('ppm/login');
    }
    public function attempt()
    {
        $this->response->setHeader('Cache-Control','no-store');
        if(auth('session')->loggedIn())return redirect()->to(site_url('/'));
        if(!service('throttler')->check('ppm-login-'.hash('sha256',$this->request->getIPAddress()),10,60))return redirect()->to(site_url('login'))->with('error','Too many attempts. Try again later.');
        $email=$this->request->getPost('email');$password=$this->request->getPost('password');
        if(!is_string($email)||!is_string($password)||strlen($email)>254||strlen($password)>1024)return redirect()->to(site_url('login'))->with('error','Invalid login credentials.');
        // Bind the session to the generation observed before checking the password.
        // A concurrent account change cannot upgrade an old-password login to the new generation.
        $generation=$this->credentialGeneration($email);
        if(!auth('session')->attempt(['email'=>$email,'password'=>$password])->isOK())return redirect()->to(site_url('login'))->with('error','Invalid login credentials.');
        $user=auth('session')->user();
        if(!$this->canSignIn($user)||!$this->sameGeneration($user,$generation)){auth('session')->logout();return redirect()->to(site_url('login'))->with('error','Invalid login credentials.');}
        session()->set('ppm_account_version',$generation['version']);
        return redirect()->to(site_url('/'));
    }
    public function logout()
    {
        auth('session')->logout();session()->remove('ppm_account_version');return redirect()->to(site_url('login'));
    }
    public function token()
    {
        $response=$this->response->setHeader('Cache-Control','no-store');
        if(!service('throttler')->check('ppm-api-login-'.hash('sha256',$this->request->getIPAddress()),10,60))return $response->setStatusCode(429)->setJSON(['success'=>false,'message'=>'Too many attempts.']);
        try{$body=$this->request->getJSON(true);}catch(\Throwable){$body=[];}
        $email=$body['email']??null;$password=$body['password']??null;
        if(!is_string($email)||!is_string($password)||strlen($email)>254||strlen($password)>1024)return $response->setStatusCode(401)->setJSON(['success'=>false,'message'=>'Invalid credentials.']);
        $generation=$this->credentialGeneration($email);
        $result=auth('session')->getAuthenticator()->check(['email'=>$email,'password'=>$password]);
        $user=$result->isOK()?$result->extraInfo():null;
        if(!$this->canSignIn($user)||!$this->sameGeneration($user,$generation))return $response->setStatusCode(401)->setJSON(['success'=>false,'message'=>'Invalid credentials.']);
        $token=$user->generateAccessToken('ppms-rest',['*'],Time::now()->addHours(12));
        if(!$this->sameGeneration($user,$generation)){
            $user->revokeAccessToken($token->raw_token);
            return $response->setStatusCode(401)->setJSON(['success'=>false,'message'=>'Invalid credentials.']);
        }
        return $response->setJSON(['success'=>true,'data'=>['access_token'=>$token->raw_token,'token_type'=>'Bearer','expires_in'=>43200]]);
    }
    private function accountVersion(int $id): int
    {
        return (int)(db_connect()->table('account_versions')->where('user_id',$id)->get()->getRowArray()['version']??1);
    }
    private function credentialGeneration(string $email): array
    {
        $user=auth()->getProvider()->findByCredentials(['email'=>$email]);
        return ['user_id'=>$user?(int)$user->id:null,'version'=>$user?$this->accountVersion((int)$user->id):0];
    }
    private function sameGeneration(?object $user,array $generation): bool
    {
        return $user!==null && (int)$user->id===$generation['user_id'] && $this->accountVersion((int)$user->id)===$generation['version'];
    }
    private function canSignIn(?object $user): bool
    {
        return $user!==null && (bool)$user->active && !$user->isBanned() && $user->isActivated() && $user->can('ppm.read');
    }
    public function revoke()
    {
        $user=auth('tokens')->user();
        if($user){$token=auth('tokens')->getAuthenticator()->getBearerToken();if($token)$user->revokeAccessToken($token);}
        return $this->response->setHeader('Cache-Control','no-store')->setJSON(['success'=>true]);
    }
}
