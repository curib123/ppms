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
            // Account forms include passwords. Do not flash posted input into the session.
            if ($returnPath !== null && !$error instanceof Forbidden) {
                return $this->notice($returnPath, 'error', $error->getMessage());
            }
            $status = match (true) {
                $error instanceof Forbidden => 403,
                $error instanceof Conflict => 409,
                default => 422,
            };
            return $this->response
                ->setStatusCode($status)
                ->setBody(view('ppm/error', ['message' => $error->getMessage()]));
        } catch (Throwable $error) {
            log_message('error', 'Administration request failed: {kind}', ['kind' => get_class($error)]);
            return $this->response
                ->setStatusCode(500)
                ->setBody(view('ppm/error', ['message' => 'Unexpected server error.']));
        }
    }

    private function notice(string $path, string $kind, string $message)
    {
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
            return $this->notice($path, 'success', 'Account and department access updated.');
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
            $saved = (new RoleService(db_connect()))->save($user, $code, $this->request->getPost());
            return $this->notice(
                'administration/roles?role=' . rawurlencode($saved),
                'success',
                $code === null ? 'Role created.' : 'Role updated.'
            );
        }, $path);
    }
}
