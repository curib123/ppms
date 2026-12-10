<?php

namespace App\Controllers\Web;

use App\Controllers\BaseController;
use App\Modules\Administration\AdministrationService;
use App\Modules\Administration\RoleService;
use App\Modules\Core\Access;
use App\Modules\Core\Conflict;
use App\Modules\Core\Forbidden;
use App\Modules\Forms\ConfigurationService;
use DomainException;
use Throwable;

final class Administration extends BaseController
{
    private function run(callable $work, ?string $returnPath = null)
    {
        helper(['url', 'form']);
        $this->response->setHeader('Cache-Control', 'no-store');
        try {
            $user = auth('session')->user();
            if (!$user) {
                throw new Forbidden('Authentication required.');
            }
            Access::require($user, 'ppm.read');
            return $work($user, new AdministrationService(db_connect()));
        } catch (Forbidden | Conflict | DomainException $error) {
            $status = match (true) {
                $error instanceof Forbidden => 403,
                $error instanceof Conflict => 409,
                default => 422,
            };
            if ($this->request->isAJAX()) {
                return $this->editorResponse($status, $error->getMessage());
            }
            // Account forms include passwords. Do not flash posted input into the session.
            if ($returnPath !== null && !$error instanceof Forbidden) {
                return $this->notice($returnPath, 'error', $error->getMessage());
            }
            return $this->response
                ->setStatusCode($status)
                ->setBody(view('ppm/error', ['message' => $error->getMessage()]));
        } catch (Throwable $error) {
            log_message('error', 'Administration request failed: {kind}', ['kind' => get_class($error)]);
            if ($this->request->isAJAX()) {
                return $this->editorResponse(500, 'Unexpected server error. The save could not be confirmed. Check the list before retrying.');
            }
            return $this->response
                ->setStatusCode(500)
                ->setBody(view('ppm/error', ['message' => 'Unexpected server error.']));
        }
    }

    private function editorResponse(int $status, string $message, array $data = [])
    {
        return $this->response->setStatusCode($status)->setJSON([
            'message' => $message,
            'csrf' => ['name' => csrf_token(), 'value' => csrf_hash()],
        ] + $data);
    }

    private function notice(string $path, string $kind, string $message, array $data = [])
    {
        if ($this->request->isAJAX()) {
            return $this->editorResponse(200, $message, $data);
        }
        // Grid requests also open the session. Keep this message until the destination page reads it.
        session()->setTempdata('ppm_administration_notice', [
            'path' => $path,
            'kind' => $kind,
            'message' => $message,
        ], 120);
        return redirect()->to(site_url($path));
    }

    private function pageNotice(string $path): array
    {
        $notice = session()->getTempdata('ppm_administration_notice');
        if ($notice === null || $notice['path'] !== $path) {
            return [];
        }
        session()->removeTempdata('ppm_administration_notice');
        return [$notice['kind'] => $notice['message']];
    }

    public function index()
    {
        return $this->run(function ($user, $service) {
            $data = $service->overview($user, $this->request->getGet());
            if ($this->request->isAJAX() && $this->request->getGet('editor') === '1') {
                $editor = $data['showPeople'] ? 'account' : 'master';
                return $this->response->setBody(view('ppm/editors/' . $editor, $data));
            }
            $path = 'administration';
            if (!empty($data['editingUser'])) {
                $path .= '?user=' . $data['editingUser']['id'];
            } elseif (!$data['showPeople']) {
                $path .= '?type=' . rawurlencode($data['masterType']);
                if ($data['editingMaster']) {
                    $path .= '&master=' . $data['editingMaster']['id'];
                }
            }
            return view('ppm/layout', $data + [
                'page' => 'administration',
                'user' => $user,
                'pageNotice' => $this->pageNotice($path),
            ]);
        });
    }

    public function createMaster(string $type)
    {
        $path = 'administration?type=' . rawurlencode($type);
        return $this->run(function ($user) use ($type, $path) {
            (new ConfigurationService(db_connect()))->master($user, $type, $this->request->getPost());
            return $this->notice($path, 'success', 'Master record created.');
        }, $path);
    }

    public function usersGrid()
    {
        return $this->run(fn ($user, $service) => $this->response->setJSON($service->userGrid($user, $this->request->getGet())));
    }

    public function masterGrid($type)
    {
        return $this->run(fn ($user, $service) => $this->response->setJSON($service->masterGrid($user, $type, $this->request->getGet())));
    }

    public function createUser()
    {
        return $this->run(function ($user, $service) {
            $account = $service->createUser($user, $this->request->getPost());
            return $this->notice('administration?user=' . $account['id'], 'success', 'Account created.');
        }, 'administration');
    }

    public function updateUser($id)
    {
        $path = 'administration?user=' . (int) $id;
        return $this->run(function ($user, $service) use ($id, $path) {
            $service->updateUser($user, (int) $id, $this->request->getPost());
            // Finishing an edit of your own account goes through the session revision check.
            $data = (int) $user->id === (int) $id ? ['redirect' => site_url($path)] : [];
            return $this->notice($path, 'success', 'Account and department access updated.', $data);
        }, $path);
    }

    public function updateMaster($type, $id)
    {
        $path = 'administration?type=' . rawurlencode($type) . '&master=' . (int) $id;
        return $this->run(function ($user, $service) use ($type, $id, $path) {
            $service->updateMaster($user, $type, (int) $id, $this->request->getPost());
            return $this->notice($path, 'success', 'Master data updated. Historical references are preserved.');
        }, $path);
    }

    public function roles()
    {
        return $this->run(function ($user) {
            $selected = $this->request->getGet('role') ?? '';
            if (!is_string($selected)) {
                throw new DomainException('Role not found.');
            }
            $data = (new RoleService(db_connect()))->overview($user, $selected);
            if ($this->request->isAJAX() && $this->request->getGet('editor') === '1') {
                return $this->response->setBody(view('ppm/editors/role', $data));
            }
            $path = 'administration/roles' . ($selected === '' ? '' : '?role=' . rawurlencode($selected));
            return view('ppm/layout', $data + [
                'page' => 'roles',
                'user' => $user,
                'pageNotice' => $this->pageNotice($path),
            ]);
        });
    }

    public function saveRole(?string $code = null)
    {
        $path = 'administration/roles' . ($code === null ? '' : '?role=' . rawurlencode($code));
        return $this->run(function ($user) use ($code) {
            $roles = new RoleService(db_connect());
            $saved = $roles->save($user, $code, $this->request->getPost());
            $data = $this->request->isAJAX()
                ? ['roleRows' => view('ppm/components/role_rows', ['roles' => $roles->catalog()])]
                : [];
            if ($this->request->isAJAX() && $user->inGroup($saved)) {
                $accountRevision = db_connect()->table('account_versions')->where('user_id', $user->id)->get()->getRowArray();
                if ((int) session('ppm_account_version') !== (int) ($accountRevision['version'] ?? 1)) {
                    // A role edit can revoke the acting administrator's session too.
                    $data['redirect'] = site_url('administration/roles?role=' . rawurlencode($saved));
                }
            }
            return $this->notice(
                'administration/roles?role=' . rawurlencode($saved),
                'success',
                $code === null ? 'Role created.' : 'Role updated.',
                $data
            );
        }, $path);
    }
}
