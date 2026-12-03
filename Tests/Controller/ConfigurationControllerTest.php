<?php

namespace Xiidea\EasyConfigBundle\Tests\Controller;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Xiidea\EasyConfigBundle\Controller\ConfigurationController;
use Xiidea\EasyConfigBundle\Services\Manager\ConfigManager;

/**
 * POST /save/{key} and /user/save/{key}: a non-author must not reach form handling or storage.
 */
class ConfigurationControllerTest extends TestCase
{
    public function testSaveUnknownGroupIsNotFound(): void
    {
        $manager = $this->manager(exists: false, canEdit: false);
        $manager->expects($this->never())->method('saveGroupData');

        $this->expectException(NotFoundHttpException::class);
        (new ConfigurationController())->save('missing', new Request(), $manager);
    }

    public function testSaveWithoutAuthorRoleIsDeniedBeforeTheFormIsBound(): void
    {
        $manager = $this->manager(exists: true, canEdit: false);
        $manager->expects($this->never())->method('getConfigurationGroupForm');
        $manager->expects($this->never())->method('saveGroupData');

        $this->expectException(AccessDeniedException::class);
        (new ConfigurationController())->save('dashboard', new Request(), $manager);
    }

    public function testAuthorSaves(): void
    {
        $manager = $this->manager(exists: true, canEdit: true);
        $manager->method('getConfigurationGroupForm')->willReturn($this->submittedForm());
        $manager->method('getConfigurationGroupLabel')->willReturn('Dashboard');
        $manager->expects($this->once())->method('saveGroupData')->with('dashboard');

        $response = (new ConfigurationController())->save('dashboard', new Request(), $manager);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testUserSaveOfAGlobalGroupIsNotFound(): void
    {
        $manager = $this->manager(exists: true, canEdit: true, ownKey: false);
        $manager->expects($this->never())->method('saveUserGroupData');

        $this->expectException(NotFoundHttpException::class);
        (new ConfigurationController())->saveUserConfig('app', new Request(), $manager);
    }

    public function testUserSaveWithoutAuthorRoleIsDenied(): void
    {
        $manager = $this->manager(exists: true, canEdit: false, ownKey: true);
        $manager->expects($this->never())->method('saveUserGroupData');

        $this->expectException(AccessDeniedException::class);
        (new ConfigurationController())->saveUserConfig('alice.dashboard', new Request(), $manager);
    }

    public function testUserSavesOwnGroup(): void
    {
        $manager = $this->manager(exists: true, canEdit: true, ownKey: true);
        $manager->method('getConfigurationGroupForm')->willReturn($this->submittedForm());
        $manager->method('getConfigurationGroupLabel')->willReturn('Dashboard');
        $manager->expects($this->once())->method('saveUserGroupData')->with('alice.dashboard');

        (new ConfigurationController())->saveUserConfig('alice.dashboard', new Request(), $manager);
    }

    private function manager(bool $exists, bool $canEdit, bool $ownKey = false): ConfigManager
    {
        $manager = $this->createMock(ConfigManager::class);
        $manager->method('hasConfigurationGroup')->willReturn($exists);
        $manager->method('canEdit')->willReturn($canEdit);
        $manager->method('isOwnUserKey')->willReturn($ownKey);

        return $manager;
    }

    private function submittedForm(): FormInterface
    {
        $form = $this->createStub(FormInterface::class);
        $form->method('isSubmitted')->willReturn(true);
        $form->method('isValid')->willReturn(true);

        return $form;
    }
}
