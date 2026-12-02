<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Repositories\AdminMenuRepository;
use OpenNfse\Services\AdminMenuService;
use PHPUnit\Framework\TestCase;

/**
 * Decisão do item OpenNfse no menu do admin: opção, acesso do papel ao addon, cache de 60 s na
 * sessão e falhas. Dados fictícios.
 */
final class AdminMenuServiceTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function testShownForAdminWithAccess(): void
    {
        $source = new FakeAdminMenuSource();
        $session = [];

        $menu = (new AdminMenuService($source))->resolve(7, $session, false, self::NOW);

        $this->assertIsArray($menu);
        $this->assertSame('danger', $menu['state']);
        $this->assertSame(2, $menu['count']);
    }

    public function testSettingOffHidesMenu(): void
    {
        $source = new FakeAdminMenuSource();
        $source->config = ['admin_top_menu' => '0'];
        $session = [];

        $this->assertNull((new AdminMenuService($source))->resolve(7, $session, false, self::NOW));
        $this->assertSame(0, $source->countCalls, 'sem consultas de contagem com a opção desligada');
    }

    public function testSettingDefaultsToOnWithoutColumnOrConfig(): void
    {
        $this->assertTrue(AdminMenuService::isEnabled([]));
        $this->assertTrue(AdminMenuService::isEnabled(['admin_top_menu' => 1]));
        $this->assertFalse(AdminMenuService::isEnabled(['admin_top_menu' => 0]));
    }

    public function testAdminWithoutAddonAccessSeesNothing(): void
    {
        $source = new FakeAdminMenuSource();
        $source->roleId = 3;
        $session = [];

        $this->assertNull((new AdminMenuService($source))->resolve(7, $session, false, self::NOW));
    }

    public function testUnknownAdminOrNoSessionSeesNothing(): void
    {
        $source = new FakeAdminMenuSource();
        $source->roleId = null;
        $session = [];

        $this->assertNull((new AdminMenuService($source))->resolve(7, $session, false, self::NOW));
        $this->assertNull((new AdminMenuService(new FakeAdminMenuSource()))->resolve(0, $session, false, self::NOW));
    }

    public function testAccessListParsing(): void
    {
        $this->assertSame([1, 3], AdminMenuRepository::parseRoleIds(' 1, 3,x,,0,3'));
        $this->assertSame([], AdminMenuRepository::parseRoleIds(''));
        $this->assertTrue(AdminMenuService::hasAccess(3, [1, 3]));
        $this->assertFalse(AdminMenuService::hasAccess(2, [1, 3]));
        $this->assertFalse(AdminMenuService::hasAccess(null, [1, 3]));
    }

    public function testCachedForSixtySecondsInSession(): void
    {
        $source = new FakeAdminMenuSource();
        $service = new AdminMenuService($source);
        $session = [];

        $first = $service->resolve(7, $session, false, self::NOW);
        $source->falhas = 0;
        $second = $service->resolve(7, $session, false, self::NOW + 59);

        $this->assertSame($first, $second);
        $this->assertSame(1, $source->countCalls);
        $this->assertSame(7, $session[AdminMenuService::SESSION_KEY]['admin']);

        $third = $service->resolve(7, $session, false, self::NOW + 60);
        $this->assertSame(2, $source->countCalls, 'expira em 60 s');
        $this->assertSame('warn', $third['state'], 'sem falhas, o amarelo da fila aparece');
    }

    public function testFreshBypassesCacheOnAddonPages(): void
    {
        $source = new FakeAdminMenuSource();
        $service = new AdminMenuService($source);
        $session = [];

        $service->resolve(7, $session, false, self::NOW);
        $source->config = ['admin_top_menu' => '0'];

        $this->assertNull($service->resolve(7, $session, true, self::NOW + 5));
        $this->assertNull($service->resolve(7, $session, false, self::NOW + 6), 'o cache passa a guardar o desligado');
    }

    public function testCacheIsPerAdmin(): void
    {
        $source = new FakeAdminMenuSource();
        $service = new AdminMenuService($source);
        $session = [];

        $service->resolve(7, $session, false, self::NOW);
        $service->resolve(8, $session, false, self::NOW + 1);

        $this->assertSame(2, $source->countCalls);
    }

    public function testCacheFromTheFutureIsIgnored(): void
    {
        $source = new FakeAdminMenuSource();
        $session = [AdminMenuService::SESSION_KEY => ['admin' => 7, 'at' => self::NOW + 500, 'menu' => null]];

        $menu = (new AdminMenuService($source))->resolve(7, $session, false, self::NOW);

        $this->assertIsArray($menu);
    }

    public function testErrorHidesMenuAndIsCached(): void
    {
        $source = new FakeAdminMenuSource();
        $source->fail = true;
        $service = new AdminMenuService($source);
        $session = [];

        $this->assertNull($service->resolve(7, $session, false, self::NOW));
        $source->fail = false;
        $this->assertNull($service->resolve(7, $session, false, self::NOW + 10));
        $this->assertSame(1, $source->countCalls);
    }

    public function testUpdateFailureKeepsMenu(): void
    {
        $source = new FakeAdminMenuSource();
        $source->updateFail = true;
        $session = [];

        $menu = (new AdminMenuService($source))->resolve(7, $session, false, self::NOW);

        $this->assertIsArray($menu);
        $this->assertNull($menu['update']);
    }

    public function testUpdateNoticeComesFromSavedStatus(): void
    {
        $source = new FakeAdminMenuSource();
        $source->update = ['update_available' => true, 'current_version' => '1.0.15', 'latest_version' => '1.0.16'];
        $session = [];

        $menu = (new AdminMenuService($source))->resolve(7, $session, false, self::NOW);

        $this->assertSame('1.0.16', $menu['update']['version']);
    }
}
