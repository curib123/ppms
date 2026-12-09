<?php

namespace App\Controllers;

use CodeIgniter\I18n\Time;
use Throwable;

final class AuthController extends BaseController
{
    public function login()
    {
        helper(['url', 'form']);
        $this->response->setHeader('Cache-Control', 'no-store');
        if (auth('session')->loggedIn()) {
            return redirect()->to(site_url('/'));
        }
        return view('ppm/login');
    }

    public function attempt()
    {
        $this->response->setHeader('Cache-Control', 'no-store');
        $auth = auth('session');
        if ($auth->loggedIn()) {
            return redirect()->to(site_url('/'));
        }
        $throttleKey = 'ppm-login-' . hash('sha256', $this->request->getIPAddress());
        if (!service('throttler')->check($throttleKey, 10, 60)) {
            return redirect()->to(site_url('login'))->with('error', 'Too many attempts. Try again later.');
        }

        $email = $this->request->getPost('email');
        $password = $this->request->getPost('password');
        if (!$this->validCredentialInput($email, $password)) {
            return redirect()->to(site_url('login'))->with('error', 'Invalid login credentials.');
        }

        // A concurrent security change invalidates the generation used for this sign-in.
        $generation = $this->credentialGeneration($email);
        if (!$auth->attempt(['email' => $email, 'password' => $password])->isOK()) {
            return redirect()->to(site_url('login'))->with('error', 'Invalid login credentials.');
        }
        $user = $auth->user();
        if (!$this->canSignIn($user) || !$this->sameGeneration($user, $generation)) {
            $auth->logout();
            return redirect()->to(site_url('login'))->with('error', 'Invalid login credentials.');
        }
        session()->set('ppm_account_version', $generation['version']);
        return redirect()->to(site_url('/'));
    }

    public function logout()
    {
        auth('session')->logout();
        session()->remove('ppm_account_version');
        return redirect()->to(site_url('login'));
    }

    public function token()
    {
        $response = $this->response->setHeader('Cache-Control', 'no-store');
        $throttleKey = 'ppm-api-login-' . hash('sha256', $this->request->getIPAddress());
        if (!service('throttler')->check($throttleKey, 10, 60)) {
            return $response->setStatusCode(429)->setJSON(['success' => false, 'message' => 'Too many attempts.']);
        }
        try {
            $body = $this->request->getJSON(true);
        } catch (Throwable) {
            $body = [];
        }

        $email = $body['email'] ?? null;
        $password = $body['password'] ?? null;
        $invalidCredentials = ['success' => false, 'message' => 'Invalid credentials.'];
        if (!$this->validCredentialInput($email, $password)) {
            return $response->setStatusCode(401)->setJSON($invalidCredentials);
        }

        $generation = $this->credentialGeneration($email);
        $result = auth('session')->getAuthenticator()->check(['email' => $email, 'password' => $password]);
        $user = $result->isOK() ? $result->extraInfo() : null;
        if (!$this->canSignIn($user) || !$this->sameGeneration($user, $generation)) {
            return $response->setStatusCode(401)->setJSON($invalidCredentials);
        }
        $token = $user->generateAccessToken('ppms-rest', ['*'], Time::now()->addHours(12));
        if (!$this->sameGeneration($user, $generation)) {
            $user->revokeAccessToken($token->raw_token);
            return $response->setStatusCode(401)->setJSON($invalidCredentials);
        }
        return $response->setJSON([
            'success' => true,
            'data' => [
                'access_token' => $token->raw_token,
                'token_type' => 'Bearer',
                'expires_in' => 43200,
            ],
        ]);
    }

    private function validCredentialInput(mixed $email, mixed $password): bool
    {
        return is_string($email) && is_string($password) && strlen($email) <= 254 && strlen($password) <= 1024;
    }

    private function accountVersion(int $id): int
    {
        $row = db_connect()->table('account_versions')->where('user_id', $id)->get()->getRowArray();
        return (int) ($row['version'] ?? 1);
    }

    private function credentialGeneration(string $email): array
    {
        $user = auth()->getProvider()->findByCredentials(['email' => $email]);
        $id = $user ? (int) $user->id : null;
        return ['user_id' => $id, 'version' => $id === null ? 0 : $this->accountVersion($id)];
    }

    private function sameGeneration(?object $user, array $generation): bool
    {
        return $user !== null
            && (int) $user->id === $generation['user_id']
            && $this->accountVersion((int) $user->id) === $generation['version'];
    }

    private function canSignIn(?object $user): bool
    {
        return $user !== null && (bool) $user->active && !$user->isBanned() && $user->isActivated() && $user->can('ppm.read');
    }

    public function revoke()
    {
        $auth = auth('tokens');
        $user = $auth->user();
        if ($user) {
            $token = $auth->getAuthenticator()->getBearerToken();
            if ($token) {
                $user->revokeAccessToken($token);
            }
        }
        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON(['success' => true]);
    }
}
