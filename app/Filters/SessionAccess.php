<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Filters\SessionAuth;

/**
 * Shield authenticates the session. Account revisions revoke browser sessions
 * after password, role, department or enabled-state changes.
 */
final class SessionAccess implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (!$request instanceof IncomingRequest) {
            return;
        }
        $result = (new SessionAuth())->before($request, $arguments);
        if ($result !== null) {
            return $result;
        }

        $user = auth('session')->user();
        if (!$user) {
            return redirect()->to(site_url('login'));
        }
        $accountRevision = db_connect()->table('account_versions')->where('user_id', $user->id)->get()->getRowArray();
        $current = (int) ($accountRevision['version'] ?? 1);
        if (!(bool) $user->active || !$user->can('ppm.read') || (int) session('ppm_account_version') !== $current) {
            auth('session')->logout();
            session()->remove('ppm_account_version');
            return redirect()->to(site_url('login'))->with('error', 'Your account changed. Please sign in again.');
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        $response->setHeader('Cache-Control', 'no-store');
    }
}
