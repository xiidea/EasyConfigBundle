<?php

namespace Xiidea\EasyConfigBundle\Tests\Fixtures;

use Symfony\Component\Form\FormFactory;
use Symfony\Component\Form\FormInterface;
use Xiidea\EasyConfigBundle\Services\FormGroup\ConfigGroupInterface;

class TestConfigGroup implements ConfigGroupInterface
{
    public array $lastOptions = [];

    public function __construct(
        private string $nameSpace,
        private ?string $authorLevel,
        private ?FormInterface $form = null,
    ) {
    }

    public function getForm(FormFactory $formFactory, $data = null, array $options = []): FormInterface
    {
        $this->lastOptions = $options;

        return $this->form;
    }

    public function getLabel(): string
    {
        return ucfirst($this->nameSpace);
    }

    public function getNameSpace(): string
    {
        return $this->nameSpace;
    }

    public function getAuthorSecurityLevels(): ?string
    {
        return $this->authorLevel;
    }

    public function getViewSecurityLevels(): ?string
    {
        return null;
    }
}
