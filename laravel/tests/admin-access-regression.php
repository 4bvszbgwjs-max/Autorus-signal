<?php

use App\Admin\AdminAccounts;
use App\Http\AdminAccess;
use App\Http\AdminController;
use App\Notifications\AdminTransfer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
});

if (! $app->environment('testing')) {
    fwrite(STDERR, "Use APP_ENV=testing with a migrated, disposable PostgreSQL database.\n");
    exit(1);
}

$accounts = $app->make(AdminAccounts::class);
if ($accounts->requiresLogin()) {
    throw new RuntimeException('The regression requires an empty account directory.');
}
$guard = $app->make(AdminAccess::class);
config(['homer.admin_password_hash' => password_hash('shared-test-password', PASSWORD_BCRYPT)]);
$sessionRequest = function (): Request {
    $request = Request::create('/admin');
    $request->setLaravelSession(new Store('admin-test', new ArraySessionHandler(1)));

    return $request;
};
$credentials = fn (string $login, string $role): array => [
    'login' => $login, 'role' => $role, 'active' => true,
    'password' => 'personal-test-password', 'password_confirmation' => 'personal-test-password',
];

DB::beginTransaction();
try {
    $legacy = $sessionRequest();
    if (! $accounts->authenticate($legacy, null, 'shared-test-password')) {
        throw new RuntimeException('Legacy login failed before creating a personal administrator.');
    }
    $accounts->save($credentials('test-admin', 'admin'), 'console');
    $accounts->save($credentials('test-reader', 'viewer'), 'test-admin');
    if ($accounts->identity($legacy) !== null || $accounts->authenticate($legacy, null, 'shared-test-password')) {
        throw new RuntimeException('Legacy credentials or session remained active.');
    }
    $viewer = $sessionRequest();
    if (! $accounts->authenticate($viewer, 'TEST-READER', 'personal-test-password')) {
        throw new RuntimeException('Personal login failed.');
    }
    $callback = fn () => response('allowed');
    $guard->handle($viewer, $callback, 'read');
    foreach (['write', 'admin'] as $scope) {
        try {
            $guard->handle($viewer, $callback, $scope);
            throw new RuntimeException('A viewer gained '.$scope.' access.');
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 403) {
                throw $exception;
            }
        }
    }
    $readerId = $accounts->query()->where('login', 'test-reader')->value('id');
    $accounts->save(['login' => 'test-reader', 'role' => 'viewer', 'active' => false], 'test-admin', $readerId);
    if ($accounts->identity($viewer) !== null) {
        throw new RuntimeException('A disabled account kept its session.');
    }
    $accounts->save(['login' => 'test-reader', 'role' => 'viewer', 'active' => true], 'test-admin', $readerId);
    if ($accounts->identity($viewer) !== null) {
        throw new RuntimeException('Reactivating an account restored a revoked session.');
    }
    $secondViewerSession = $sessionRequest();
    if (! $accounts->authenticate($secondViewerSession, 'test-reader', 'personal-test-password')) {
        throw new RuntimeException('Fresh login after reactivation failed.');
    }
    foreach (['operator', 'viewer'] as $role) {
        $accounts->save(['login' => 'test-reader', 'role' => $role, 'active' => true], 'test-admin', $readerId);
        if ($accounts->identity($secondViewerSession) !== null) {
            throw new RuntimeException('Changing a role restored an old session.');
        }
    }
    $adminId = $accounts->query()->where('login', 'test-admin')->value('id');
    try {
        $accounts->save(['login' => 'test-admin', 'role' => 'viewer', 'active' => true], 'test-admin', $adminId);
        throw new RuntimeException('The last active administrator was demoted.');
    } catch (ValidationException $error) {
        if (! array_key_exists('role', $error->errors())) {
            throw $error;
        }
    }
    $entries = DB::table('admin_audit')->where('actor', 'test-admin')->orderBy('id')->pluck('action')->all();
    if ($entries !== ['create', 'update', 'update', 'update', 'update']) {
        throw new RuntimeException('The audit journal did not match committed actions.');
    }

    $admin = $sessionRequest();
    if (! $accounts->authenticate($admin, 'test-admin', 'personal-test-password')) {
        throw new RuntimeException('Administrative login failed.');
    }
    $recipient = DB::table('recipients')->insertGetId([
        'phone' => 'review-fixture', 'email' => 'old@example.invalid',
        'applicationFirebaseToken' => 'test-token', 'createdAt' => now(), 'updatedAt' => now(),
    ]);
    $controller = $app->make(AdminController::class);
    $transfer = $app->make(AdminTransfer::class);
    foreach ([
        [['name' => 'Updated'], 'old@example.invalid'],
        [['email' => null], null],
        [['email' => 'updated@example.invalid'], 'updated@example.invalid'],
        [['email' => ''], null],
    ] as [$fields, $expected]) {
        $form = Request::create('/admin/recipient/'.$recipient, 'POST', ['fields' => $fields + ['applicationFirebaseToken' => null]]);
        $form->setLaravelSession($admin->session());
        $guard->handle($form, fn (Request $request) => $controller->save($request, $transfer, 'recipient', (string) $recipient), 'write');
        $row = DB::table('recipients')->find($recipient);
        if ($row->email !== $expected || $row->applicationFirebaseToken !== 'test-token') {
            throw new RuntimeException('Saving the recipient form did not handle the email or hidden token correctly.');
        }
    }
    $channel = 'admin-disable-fixture';
    DB::table('channels')->insert([
        'code' => $channel, 'name' => 'Synthetic channel', 'sender' => 'notices', 'config' => 'fixture',
        'createdAt' => now(), 'updatedAt' => now(),
    ]);
    DB::table('recipients')->where('id', $recipient)->update(['isSubscribe' => false]);
    $preview = Request::create('/admin/scenario/preview', 'POST', [
        'preview_phone' => 'review-fixture',
        'fields' => ['messageType' => '2', 'channelsFirstOf' => json_encode([['channel' => $channel, 'isActive' => true]], JSON_THROW_ON_ERROR)],
    ]);
    $preview->setLaravelSession($admin->session());
    $response = $guard->handle($preview, fn (Request $request) => $controller->preview(
        $request, $app->make(App\Notifications\Directory::class), $app->make(App\Notifications\ScenarioRouting::class),
    ), 'write');
    if ($response->getSession()->get('scenario_preview') !== [] || ! $response->getSession()->get('scenario_preview_unsubscribed')) {
        throw new RuntimeException('The preview did not report the same marketing opt-out as delivery.');
    }
    $form = Request::create('/admin/channel/remove/'.$channel, 'POST');
    $form->setLaravelSession($admin->session());
    $response = $guard->handle($form, fn (Request $request) => $controller->delete($request, $transfer, 'channel', $channel), 'write');
    if ($response->getSession()->get('status') !== 'Канал отключён.'
        || ! DB::table('channels')->where('code', $channel)->value('isDeleted')) {
        throw new RuntimeException('Channel disabling did not report its actual result.');
    }
} finally {
    DB::rollBack();
}

echo "Administrative accounts, permissions, revocation, audit and recipient form checks passed.\n";
