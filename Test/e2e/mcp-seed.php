<?php
// Fixture for mcp.sh: people with tracked hours and a project with invoice defaults. Prints JSON.
require '/var/www/app/app/common.php';

$db = $container['db'];
$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($db);
$out = ['users' => [], 'tokens' => [], 'timereport' => isset($container['timeReportModel'])];
$project = $out['project'] = (int) $container['projectModel']->create(['name' => 'Acme']);
foreach (['manager' => 'project-manager', 'member' => 'project-member', 'viewer' => 'project-viewer', 'stranger' => ''] as $name => $role) {
    $password = bin2hex(random_bytes(8));
    $id = (int) $container['userModel']->create(['username' => $name, 'name' => ucfirst($name), 'password' => $password, 'timezone' => 'America/New_York']);
    if ($role !== '') {
        $container['projectUserRoleModel']->addUser($project, $id, $role);
    }
    $out['users'][$name] = ['id' => $id, 'password' => $password];
    $out['tokens'][$name] = $name . ':' . $tokens->issue($id, 'live', 'write', null)['token'];
}
$out['tokens']['reader'] = 'member:' . $tokens->issue($out['users']['member']['id'], 'read', 'read', null)['token'];

$track = static function (string $name, string $title, float $hours, string $when) use ($container, $db, $project, $out): void {
    $user = $out['users'][$name]['id'];
    $task = (int) $container['taskCreationModel']->create(['project_id' => $project, 'title' => $title, 'owner_id' => $user]);
    $subtask = (int) $container['subtaskModel']->create(['task_id' => $task, 'title' => 'S', 'user_id' => $user]);
    $start = strtotime($when . ' UTC');
    $db->table('subtask_time_tracking')->insert(['user_id' => $user, 'subtask_id' => $subtask, 'start' => $start, 'end' => $start + (int) ($hours * 3600), 'time_spent' => $hours]);
};
$track('member', 'Design & build', 1.5, '2026-03-02 15:00');
$track('member', 'Thirds', 2.33, '2026-03-09 15:00');
$track('member', 'Late in New York', 1.25, '2026-04-01 02:30');
$track('member', 'April', 8.0, '2026-04-01 12:00');
$track('manager', 'Review', 4.0, '2026-03-03 15:00');

$container['configModel']->save(['timeinvoice_rate' => '80', 'timeinvoice_tax_enabled' => '1', 'timeinvoice_tax_rate' => '8.875',
    'timeinvoice_business' => json_encode(['name' => 'Me LLC', 'address' => 'Private street 1', 'email' => 'me@example.org'])]);
(new Kanboard\Plugin\TimeInvoice\Model\ProjectSettingsModel($container))->save($project, [
    'rate' => 95.5, 'terms_days' => 14, 'currency' => ['code' => 'EUR', 'symbol' => '€'],
    'client' => ['name' => 'Globex & Co', 'address' => 'Main 1', 'email' => 'ap@globex.example'],
]);
echo json_encode($out);
