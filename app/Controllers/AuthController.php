<?php
namespace App\Controllers;

use CodeIgniter\I18n\Time;
final class AuthController extends BaseController
{
    public function login()
    {
        helper(['url','form']);
        if(auth('session')->loggedIn())return redirect()->to(site_url('/'));
        return view('ppm/login');
    }
    public function attempt()
    {
        if(!service('throttler')->check('ppm-login-'.hash('sha256',$this->request->getIPAddress()),10,60))return redirect()->to(site_url('login'))->with('error','Too many attempts. Try again later.');
        $email=$this->request->getPost('email');$password=$this->request->getPost('password');
        if(!is_string($email)||!is_string($password)||strlen($email)>254||strlen($password)>1024||!auth('session')->attempt(['email'=>$email,'password'=>$password])->isOK())return redirect()->to(site_url('login'))->with('error','Invalid login credentials.');
        return redirect()->to(site_url('/'));
    }
    public function logout()
    {
        auth('session')->logout();return redirect()->to(site_url('login'));
    }
    public function token()
    {
        $response=$this->response->setHeader('Cache-Control','no-store');
        if(!service('throttler')->check('ppm-api-login-'.hash('sha256',$this->request->getIPAddress()),10,60))return $response->setStatusCode(429)->setJSON(['success'=>false,'message'=>'Too many attempts.']);
        try{$body=$this->request->getJSON(true);}catch(\Throwable){$body=[];}
        $email=$body['email']??null;$password=$body['password']??null;
        if(!is_string($email)||!is_string($password)||strlen($email)>254||strlen($password)>1024)return $response->setStatusCode(401)->setJSON(['success'=>false,'message'=>'Invalid credentials.']);
        $result=auth('session')->getAuthenticator()->check(['email'=>$email,'password'=>$password]);
        $user=$result->isOK()?$result->extraInfo():null;
        if(!$user||$user->isBanned()||!$user->isActivated()||!$user->can('ppm.read'))return $response->setStatusCode(401)->setJSON(['success'=>false,'message'=>'Invalid credentials.']);
        $token=$user->generateAccessToken('ppms-rest',['*'],Time::now()->addHours(12));
        return $response->setJSON(['success'=>true,'data'=>['access_token'=>$token->raw_token,'token_type'=>'Bearer','expires_in'=>43200]]);
    }
    public function revoke()
    {
        $user=auth('tokens')->user();
        if($user){$token=auth('tokens')->getAuthenticator()->getBearerToken();if($token)$user->revokeAccessToken($token);}
        return $this->response->setHeader('Cache-Control','no-store')->setJSON(['success'=>true]);
    }
}
