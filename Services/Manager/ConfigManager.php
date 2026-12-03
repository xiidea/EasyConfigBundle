<?php

namespace Xiidea\EasyConfigBundle\Services\Manager;

use Doctrine\DBAL\Types\Types;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Xiidea\EasyConfigBundle\Model\BaseConfig;
use Xiidea\EasyConfigBundle\Services\FormGroup\ConfigGroupInterface;
use Xiidea\EasyConfigBundle\Services\Repository\ConfigRepositoryInterface;

class ConfigManager
{
    private array $groups = [];

    public function __construct(
        private ConfigRepositoryInterface $repository,
        private FormFactoryInterface $formFactory,
        private TokenStorageInterface $tokenStorage,
        private AuthorizationCheckerInterface $checker,
        $configurationGroups = []
    ) {
        foreach ($configurationGroups as $group) {
            $this->groups[$group->getNameSpace()] = $group;
        }
    }

    public function addConfigGroup(ConfigGroupInterface $group): void
    {
        $this->groups[$group->getNameSpace()] = $group;
    }

    /**
     * @return ConfigGroupInterface[]
     */
    public function getConfigurationGroups(): array
    {
        $username = $this->getUsername();
        $groups = [];

        foreach ($this->groups as $key => $group) {
            $groups[str_replace($username.'.', '', $key)] = $group;
        }

        return $groups;
    }

    public function getConfigurationGroupForms(): array
    {
        $return = [];

        foreach ($this->groups as $groupKey => $policyGroup) {
            $isEditable = $this->canEdit($groupKey);
            $return[] = [
                'key' => $groupKey,
                'label' => $policyGroup->getLabel(),
                'form' => $this->createFormView($policyGroup, $groupKey, $isEditable),
                'isEditable' => $isEditable,
            ];
        }

        return $return;
    }

    public function getConfigurationsByGroup(string $groupKey): array
    {
        $username = $this->getUsername();
        $configurations = $this->repository->getConfigurationByUsernameAndGroup(
            $username,
            $groupKey
        );
        $results = [];

        /**
         * @var BaseConfig $configuration
         */
        foreach ($configurations as $configuration) {
            $key = str_replace($username.'.', '', $configuration->getId());
            $key = str_replace($groupKey.'.', '', $key);

            if (str_contains($configuration->getId(), $username)) {
                $results[$key] = $configuration->getValue();
            } elseif (!array_key_exists($key, $results)) {
                $results[$key] = $configuration->getValue();
            }
        }

        return $results;
    }

    public function getConfigurationValueByKey(string $key): string
    {
        $username = $this->getUsername();
        $configurations = $this->repository->getConfigurationByUsernameAndKey($username, $key);
        $value = '';

        /**
         * @var BaseConfig $configuration
         */
        foreach ($configurations as $configuration) {
            $value = $configuration->getValue();

            if (str_contains($configuration->getId(), $username.$key)) {
                break;
            }
        }

        return $value;
    }

    /**
     * @param $policyGroup
     * @param $groupKey
     */
    protected function createFormView(ConfigGroupInterface $policyGroup, $groupKey, bool $isEditable = true): FormView
    {
        return $policyGroup
            ->getForm($this->formFactory, $this->getConfigurationsByGroupKey($groupKey), self::formOptions($isEditable))
            ->createView();
    }

    /**
     * Options for a group form: a group the user may not edit is rendered disabled (read-only).
     */
    public static function formOptions(bool $isEditable): array
    {
        return $isEditable ? [] : ['disabled' => true];
    }

    public function hasConfigurationGroup($key): bool
    {
        return is_string($key) && isset($this->groups[$key]);
    }

    /**
     * Whether the current user may change the values of a group: the group must exist and declare an
     * author security level (getAuthorSecurityLevels()) that the user is granted. A group without one
     * is read-only.
     */
    public function canEdit($key): bool
    {
        if (!$this->hasConfigurationGroup($key)) {
            return false;
        }

        $authorLevel = $this->groups[$key]->getAuthorSecurityLevels();

        return $authorLevel !== null && $authorLevel !== '' && $this->checker->isGranted($authorLevel);
    }

    /**
     * Whether $key is a per-user group key ("<username>.<group>") of the current user.
     */
    public function isOwnUserKey($key): bool
    {
        $username = $this->getUsername();

        return is_string($key) && $username !== null && $username !== '' && str_starts_with($key, $username.'.');
    }

    public function getConfigurationsByGroupKey($group): array
    {
        return $this->repository->getValuesByGroupKey($group);
    }

    public function getConfigurationGroup($key): ConfigGroupInterface
    {
        return $this->groups[$key];
    }

    private function guessType(FormInterface $item): ?string
    {
        $getNormData = $item->getNormData();

        if (is_string($getNormData)) {
            return null;
        }

        if ($getNormData instanceof \DateTime) {
            return Types::DATE_MUTABLE;
        }

        if (is_array($getNormData)) {
            return 'json';
        }

        if (is_int($getNormData)) {
            return Types::INTEGER;
        }

        return null;
    }

    /**
     * @throws AccessDeniedException when the current user may not edit the group
     */
    public function saveGroupData($key, FormInterface $form)
    {
        $this->denyAccessUnlessCanEdit($key);

        $types = [];

        foreach ($form->all() as $item) {
            $types[$item->getName()] = $this->guessType($item);
        }

        $this->repository->saveMultiple($key, $form->getData(), $types);
    }

    /**
     * Saves the current user's own values: $key must be one of the user's "<username>.<group>" keys,
     * so a global group (e.g. "app") can never be written through this method.
     *
     * @throws AccessDeniedException when the key is not the current user's or the group is not editable
     */
    public function saveUserGroupData($key, FormInterface $form)
    {
        if (!$this->isOwnUserKey($key)) {
            throw new AccessDeniedException(sprintf('Configuration group "%s" does not belong to the current user.', (string) $key));
        }

        $this->denyAccessUnlessCanEdit($key);

        $types = [];

        foreach ($form->all() as $item) {
            $types[$item->getName()] = $this->guessType($item);
        }

        $formData = $form->getData();

        foreach ($formData as $k => $val) {
            $checkBoxKey = $k.'Preference';

            if (array_key_exists($checkBoxKey, $formData)) {
                if ($formData[$checkBoxKey]) {
                    unset($formData[$k]);
                    $this->repository->removeByKey($key.'.'.$k);
                }

                unset($types[$checkBoxKey]);
                unset($formData[$checkBoxKey]);
            }
        }

        $this->repository->saveMultiple($key, $formData, $types);
    }

    public function getConfigurationGroupForm($group, $data = null): FormInterface
    {
        if (null === $data) {
            $data = $this->getConfigurationsByGroupKey($group);
        }

        return $this->groups[$group]->getForm($this->formFactory, $data);
    }

    public function getConfigurationGroupLabel($group): string
    {
        return $this->groups[$group]->getLabel();
    }

    public function getUserConfigurationValuesByGroupKey($groupKey): array
    {
        $username = $this->getUsername();
        $configurations = $this->repository->getConfigurationByUsernameAndGroup(
            $username,
            $groupKey
        );
        $values = [];

        foreach ($configurations as $configuration) {
            $key = str_replace("{$username}.", '', $configuration->getId());
            $key = str_replace("{$groupKey}.", '', $key);

            if (str_contains($configuration->getId(), $username)) {
                $values[$key] = $configuration->getValue();
                $values[$key.'Preference'] = false;
            } elseif (!array_key_exists($key, $values)) {
                $values[$key] = $configuration->getValue();
                $values[$key.'Preference'] = true;
            }
        }

        return $values;
    }

    public function concatUsernameWithKey($key): string
    {
        $username = $this->getUsername();

        if (!str_starts_with($key, $username)) {
            $key = "{$username}.{$key}";
        }

        return $key;
    }

    public function getValueByKey(int $isGlobal, string $key): string
    {
        $username = $this->getUsername();
        $key = str_replace("{$username}.", '', $key);

        if (!$isGlobal) {
            $key = $username.'.'.$key;
        }

        $result = $this->repository->getConfigurationValue($key);

        if ($result === null) {
            $result = '';
        }

        return $result;
    }

    private function denyAccessUnlessCanEdit($key): void
    {
        if (!$this->canEdit($key)) {
            throw new AccessDeniedException(sprintf('Not allowed to edit configuration group "%s".', (string) $key));
        }
    }

    private function getUsername(): ?string
    {
        if (null == $this->tokenStorage->getToken()) {
            return '';
        }

        return $this->tokenStorage->getToken()->getUser()->getUserIdentifier();
    }

    protected function typeCast($value, $type)
    {
        if (empty($value)) {
            return null;
        }

        return match ($type) {
            Types::DATE_MUTABLE, Types::DATETIME_MUTABLE => new \DateTime($value),
            Types::BOOLEAN => (bool)$value,
            Types::INTEGER => (int)$value,
            Types::JSON => json_decode($value),
            default => $value,
        };
    }

    public function getConfigurationValue($id, $type = null)
    {
        $key = $this->concatUsernameWithKey($id);
        $value = $this->repository->getConfigurationValue($key);
        if (null === $value) {
            $value = $this->repository->getConfigurationValue($id);
        }

        if (null === $type) {
            return $value;
        }

        return $this->typeCast($value, $type);
    }

    public function getFrontendConfigValuesByGroup($group): array
    {
        $items = $this->repository->loadAllByGroup($group, true, true);
        $userItems = $this->repository->loadAllByGroup(
            $this->concatUsernameWithKey($group),
            true,
            true
        );
        foreach ($userItems as $key => $item) {
            if ('DEFAULT' === $item) {
                continue;
            }
            $items[$key] = $item;
        }

        return $items;
    }

    public function getGlobalAndUserConfigurationByKey(string $key): ?array
    {
        return $this->repository->getGlobalAndUserConfigurationByKey($this->getUsername(), $key);
    }

    public function getRepository(): ConfigRepositoryInterface
    {
        return $this->repository;
    }

    public function getConfigurationJson($id, $default = [])
    {
        $data = $this->repository->find($id);

        $data = json_decode($data->getValue(), true);

        if (json_last_error()) {
            return $default;
        }

        return array_merge_recursive($default, $data);
    }

    public function saveConfigurationJson($id, array $data)
    {
        if (empty($data)) {
            return null;
        }

        $data = json_encode($data);

        if (json_last_error()) {
            return null;
        }

        return $this->repository->save($id, $data, 'json');
    }
}
