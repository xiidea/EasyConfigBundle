<?php

namespace Xiidea\EasyConfigBundle\Tests\Services\Manager;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Authorization\Voter\RoleVoter;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Xiidea\EasyConfigBundle\Services\Manager\ConfigManager;
use Xiidea\EasyConfigBundle\Services\Repository\ConfigRepositoryInterface;
use Xiidea\EasyConfigBundle\Tests\Fixtures\TestConfigGroup;

class ConfigManagerAuthorizationTest extends TestCase
{
    public static function editCases(): iterable
    {
        yield 'admin edits admin group' => ['app', ['ROLE_SA'], true];
        yield 'user cannot edit admin group' => ['app', ['ROLE_USER'], false];
        yield 'group without author level is read-only' => ['readonly', ['ROLE_SA'], false];
        yield 'unknown group' => ['missing', ['ROLE_SA'], false];
        yield 'user edits own preferences' => ['alice.dashboard', ['ROLE_USER'], true];
    }

    /**
     * @dataProvider editCases
     */
    #[DataProvider('editCases')]
    public function testCanEdit(string $key, array $roles, bool $expected): void
    {
        $this->assertSame($expected, $this->manager($roles)->canEdit($key));
    }

    public function testSaveGroupDataIsDeniedWithoutAuthorRole(): void
    {
        $repository = $this->createMock(ConfigRepositoryInterface::class);
        $repository->expects($this->never())->method('saveMultiple');

        $this->expectException(AccessDeniedException::class);
        $this->manager(['ROLE_USER'], $repository)->saveGroupData('app', $this->form(['title' => 'x']));
    }

    public function testSaveGroupDataSavesForAuthor(): void
    {
        $repository = $this->createMock(ConfigRepositoryInterface::class);
        $repository->expects($this->once())->method('saveMultiple')->with('app', ['title' => 'x']);

        $this->manager(['ROLE_SA'], $repository)->saveGroupData('app', $this->form(['title' => 'x']));
    }

    public function testSaveGroupDataIsDeniedForUnknownGroup(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->manager(['ROLE_SA'])->saveGroupData('missing', $this->form([]));
    }

    public static function foreignUserKeys(): iterable
    {
        yield 'global group' => ['app'];
        yield 'another user' => ['bob.dashboard'];
        yield 'username prefix without separator' => ['alicedashboard'];
        yield 'longer username sharing a prefix' => ['alice2.dashboard'];
    }

    /**
     * @dataProvider foreignUserKeys
     */
    #[DataProvider('foreignUserKeys')]
    public function testSaveUserGroupDataOnlyWritesOwnKeys(string $key): void
    {
        $repository = $this->createMock(ConfigRepositoryInterface::class);
        $repository->expects($this->never())->method('saveMultiple');

        $this->expectException(AccessDeniedException::class);
        // ROLE_SA would be allowed to edit "app": ownership is checked regardless.
        $this->manager(['ROLE_SA', 'ROLE_USER'], $repository)->saveUserGroupData($key, $this->form(['title' => 'x']));
    }

    public function testSaveUserGroupDataSavesOwnKey(): void
    {
        $repository = $this->createMock(ConfigRepositoryInterface::class);
        $repository->expects($this->once())->method('saveMultiple')->with('alice.dashboard', ['layout' => 'grid']);

        $this->manager(['ROLE_USER'], $repository)->saveUserGroupData('alice.dashboard', $this->form(['layout' => 'grid']));
    }

    public function testGroupFormsAreDisabledWhenNotEditable(): void
    {
        $app = new TestConfigGroup('app', 'ROLE_SA', $this->viewableForm());
        $manager = $this->manager(['ROLE_USER'], null, [$app]);

        $forms = $manager->getConfigurationGroupForms();

        $this->assertFalse($forms[0]['isEditable']);
        $this->assertSame(['disabled' => true], $app->lastOptions);
    }

    public function testGroupFormsAreEnabledForAuthor(): void
    {
        $app = new TestConfigGroup('app', 'ROLE_SA', $this->viewableForm());

        $forms = $this->manager(['ROLE_SA'], null, [$app])->getConfigurationGroupForms();

        $this->assertTrue($forms[0]['isEditable']);
        $this->assertSame([], $app->lastOptions);
    }

    private function manager(array $roles, ?ConfigRepositoryInterface $repository = null, ?array $groups = null): ConfigManager
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('alice', null, $roles), 'main', $roles));
        $checker = new AuthorizationChecker($tokenStorage, new AccessDecisionManager([new RoleVoter()]));

        $repository ??= $this->createStub(ConfigRepositoryInterface::class);
        $repository->method('getValuesByGroupKey')->willReturn([]);

        return new ConfigManager(
            $repository,
            \Symfony\Component\Form\Forms::createFormFactory(),
            $tokenStorage,
            $checker,
            $groups ?? [
                new TestConfigGroup('app', 'ROLE_SA'),
                new TestConfigGroup('readonly', null),
                new TestConfigGroup('alice.dashboard', 'ROLE_USER'),
                new TestConfigGroup('bob.dashboard', 'ROLE_USER'),
            ],
        );
    }

    private function form(array $data): FormInterface
    {
        $form = $this->createStub(FormInterface::class);
        $form->method('all')->willReturn([]);
        $form->method('getData')->willReturn($data);

        return $form;
    }

    private function viewableForm(): FormInterface
    {
        $form = $this->createStub(FormInterface::class);
        $form->method('createView')->willReturn(new \Symfony\Component\Form\FormView());

        return $form;
    }
}
