<?php

namespace App\Controllers\Api\V1;

use App\Controllers\BaseController;
use App\Modules\Administration\AdministrationService;
use App\Modules\Core\Conflict;
use App\Modules\Core\Forbidden;
use DomainException;
use JsonException;
use Throwable;

final class Administration extends BaseController
{
    private function run(callable $work)
    {
        $this->response->setHeader('Cache-Control', 'no-store');
        try {
            $user = auth('tokens')->user();
            if (!$user) {
                throw new Forbidden('Authentication required.');
            }
            $data = $work($user, new AdministrationService(db_connect()));
            return $this->response->setJSON(['success' => true, 'data' => $data, 'errors' => []]);
        } catch (Forbidden | Conflict | DomainException | JsonException $error) {
            $status = match (true) {
                $error instanceof Forbidden => 403,
                $error instanceof Conflict => 409,
                default => 422,
            };
            return $this->response->setStatusCode($status)->setJSON([
                'success' => false,
                'message' => $error->getMessage(),
                'errors' => [],
            ]);
        } catch (Throwable $error) {
            log_message('error', 'Administration API request failed: {kind}', ['kind' => get_class($error)]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unexpected server error.',
                'errors' => [],
            ]);
        }
    }

    private function body(): array
    {
        $data = $this->request->getJSON(true);
        if (!is_array($data) || array_is_list($data)) {
            throw new DomainException('JSON object required.');
        }
        return $data;
    }

    public function index()
    {
        return $this->run(fn ($user, $service) => $service->userGrid($user, $this->request->getGet()));
    }

    public function createUser()
    {
        return $this->run(fn ($user, $service) => $service->createUser($user, $this->body()));
    }

    public function updateUser($id)
    {
        return $this->run(fn ($user, $service) => $service->updateUser($user, (int) $id, $this->body()));
    }

    public function updateMaster($type, $id)
    {
        return $this->run(fn ($user, $service) => $service->updateMaster($user, $type, (int) $id, $this->body()));
    }
}
