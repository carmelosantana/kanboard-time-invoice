<?php

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\TimeInvoice\Model\InvoiceDrafts;
use Kanboard\Plugin\TimeInvoice\Model\InvoiceModel;
use Kanboard\Plugin\TimeInvoice\Model\ProjectSettingsModel;

/**
 * One project with a manager, a member, a viewer and a stranger, and a stand-in for TimeReport
 * that bills per person. Not named *Test.php: PHPUnit collects that suffix only.
 */
trait InvoiceFixture
{
    use InvoiceSchemaHelper;

    private int $projectId;
    private int $manager;
    private int $member;
    private int $viewer;
    private int $stranger;

    private function invoiceFixture(): void
    {
        $this->createInvoiceSchema();
        $this->container['invoiceModel'] = fn ($c) => new InvoiceModel($c);

        $this->projectId = $this->project('Acme');
        foreach (['manager' => 'project-manager', 'member' => 'project-member', 'viewer' => 'project-viewer', 'stranger' => ''] as $name => $role) {
            $this->$name = (int) $this->container['userModel']->create(['username' => $name, 'name' => ucfirst($name), 'password' => 'x1234567', 'role' => 'app-user']);
            if ($role !== '') {
                $this->container['projectUserRoleModel']->addUser($this->projectId, $this->$name, $role);
            }
        }
        $this->timeReport([$this->manager => [1.5, 2.333333], $this->member => [4.0]]);
        $this->container['configModel']->save([
            'timeinvoice_rate' => '80', 'timeinvoice_tax_enabled' => '1', 'timeinvoice_tax_rate' => '8.875',
            'timeinvoice_business' => json_encode(['name' => 'Me LLC', 'address' => 'Private street 1', 'email' => 'me@example.org']),
        ]);
        // Creating the project cached the settings as they were.
        $this->container['memoryCache']->flush();
        $this->signIn($this->manager);
    }

    private function drafts(): InvoiceDrafts
    {
        return new InvoiceDrafts($this->container);
    }

    private function project(string $name): int
    {
        return (int) $this->container['projectModel']->create(['name' => $name]);
    }

    private function signIn(int $userId, string $timezone = 'UTC'): void
    {
        $this->container['userModel']->update(['id' => $userId, 'timezone' => $timezone]);
        $this->container['userSession']->initialize($this->container['userModel']->getById($userId));
    }

    /** @param array<int, list<float>> $hours one breakdown row per figure, keyed by person */
    private function timeReport(array $hours): void
    {
        unset($this->container['timeReportModel']);
        $this->container['timeReportModel'] = fn ($c) => new class($c, $hours) {
            public array $calls = [];

            public function __construct(private $container, private array $hours) {}

            public function report($project, $start, $end, $group, $detail, $user)
            {
                $this->calls[] = [$project, $start, $end, $group, $detail, $user, date_default_timezone_get()];
                if (! in_array($project, $this->container['projectPermissionModel']->getActiveProjectIds($user))) {
                    throw new AccessForbiddenException('no access');
                }
                $rows = [];
                foreach ($this->hours[$user] ?? [] as $i => $hours) {
                    $rows[] = ['key' => (string) $i, 'label' => "#$i $group", 'hours' => $hours, 'task_count' => 1, 'task_ids' => [$i]];
                }
                return ['breakdown' => $rows];
            }

            public function canReportOnOthers($project, $user)
            {
                return $this->container['userSession']->isAdmin()
                    || $this->container['projectUserRoleModel']->getUserRole($project, $user) === 'project-manager';
            }

            public function participants($project, $start, $end, $user)
            {
                return array_map(static fn (array $h): array => ['name' => 'x', 'hours' => round(array_sum($h), 2)], $this->hours);
            }
        };
    }

    private function projectDefaults(array $settings): void
    {
        (new ProjectSettingsModel($this->container))->save($this->projectId, $settings);
    }

    /** Post $values to $controller->$action() and return what it answered. */
    private function post(object $controller, string $action, array $values): object
    {
        $values['csrf_token'] = $this->container['token']->getCSRFToken();
        unset($this->container['request'], $this->container['response']);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], [], $values);
        $this->container['response'] = new class($this->container) extends Response {
            public array $json = [];
            public int $status = 200;
            public string $html = '';
            public string $redirect = '';

            public function json(array $data, $statusCode = 200) { [$this->json, $this->status] = [$data, $statusCode]; }
            public function html($data, $statusCode = 200) { [$this->html, $this->status] = [$data, $statusCode]; }
            public function redirect($url, $self = false) { $this->redirect = $url; }
        };
        $controller->$action();

        return $this->container['response'];
    }
}
