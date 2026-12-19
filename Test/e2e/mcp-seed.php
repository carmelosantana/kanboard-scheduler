<?php
// Fixture for mcp.sh: an admin in New York, one project's manager, and overdue tasks. Prints ids, passwords and tokens as JSON.
require '/var/www/app/app/common.php';

const ZONE = 'America/New_York';
$db = $container['db'];
$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($db);
$out = ['passwords' => [], 'tokens' => []];
foreach (['boss' => 'app-admin', 'manager' => 'app-user', 'member' => 'app-user', 'foreign' => 'app-user'] as $name => $role) {
    $password = bin2hex(random_bytes(8));
    $ids[$name] = (int) $container['userModel']->create(['username' => $name, 'password' => $password, 'role' => $role, 'timezone' => ZONE]);
    $out['passwords'][$name] = $password;
    foreach (['' => 'write', 'Read' => 'read'] as $suffix => $scope) {
        $out['tokens'][$name . $suffix] = $name . ':' . $tokens->issue($ids[$name], $scope, $scope, null)['token'];
    }
}
foreach (['project' => 'Swept', 'other' => 'Also on', 'large' => 'Large'] as $key => $name) {
    $out[$key] = (int) $container['projectModel']->create(['name' => $name]);
}
$container['projectUserRoleModel']->addUser($out['project'], $ids['manager'], 'project-manager');
$container['projectUserRoleModel']->addUser($out['project'], $ids['member'], 'project-member');
$container['projectUserRoleModel']->addUser($out['other'], $ids['foreign'], 'project-manager');
$container['projectUserRoleModel']->addUser($out['large'], $ids['boss'], 'project-manager'); // the check closes one task there

$zone = new DateTimeZone(ZONE);
$task = static fn (int $project, string $due): int => (int) $container['taskCreationModel']->create([
    'project_id' => $project, 'title' => 'Overdue', 'creator_id' => $ids['boss'], 'date_due' => (new DateTimeImmutable($due, $zone))->getTimestamp(),
]);
$out['tasks'] = [$task($out['project'], '5 days ago 17:30'), $task($out['project'], '4 days ago 22:00')];
$out['elsewhere'] = $task($out['other'], '5 days ago 17:30');
$row = $db->table('tasks')->eq('id', $task($out['large'], '5 days ago 17:30'))->findOne();
$db->startTransaction();
for ($i = 1; $i <= 500; $i++) {
    $db->table('tasks')->insert(['id' => $row['id'] + $i] + $row);
}
$db->closeTransaction();
$out['large_first'] = (int) $row['id'];

// Every day is a working day, and today's automatic sweep counts as done, so page views start none.
$container['schedulerConfigModel']->saveSettings(['scheduler_working_days' => '1,2,3,4,5,6,7']);
foreach (['other', 'large'] as $key) {
    $container['schedulerConfigModel']->setProjectEnabled($out[$key], true);
}
$container['schedulerConfigModel']->setLastRun((new DateTimeImmutable('now', $zone))->format('Y-m-d'));
echo json_encode($out);
