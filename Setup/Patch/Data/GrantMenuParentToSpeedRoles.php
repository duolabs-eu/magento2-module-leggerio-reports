<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * 0.5.0 moved the Page Speed menu entry and its ACL resources (::speed, ::measure) under the new
 * menu "Duo Labs" (DuoLabs_Base::root). A role with selected resources that had Page Speed lacks the parent now and
 * the menu would hide the entry. Every role that is allowed DuoLabs_LeggerioReports::speed (the name since 0.6.0,
 * RenameAclResources runs first) is allowed DuoLabs_Base::root too
 * (the menu parent only: no other Duo Labs page). Idempotent.
 */
class GrantMenuParentToSpeedRoles implements DataPatchInterface
{
    private const PARENT = 'DuoLabs_Base::root';
    private const CHILD = 'DuoLabs_LeggerioReports::speed';

    /**
     * Constructor.
     *
     * @param ModuleDataSetupInterface $moduleDataSetup
     */
    public function __construct(private readonly ModuleDataSetupInterface $moduleDataSetup)
    {
    }

    /**
     * Apply the patch.
     *
     * @return $this
     */
    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('authorization_rule');
        $roles = $connection->fetchCol(
            $connection->select()->from($table, 'role_id')
                ->where('resource_id = ?', self::CHILD)->where('permission = ?', 'allow')
        );
        $has = $connection->fetchCol(
            $connection->select()->from($table, 'role_id')->where('resource_id = ?', self::PARENT)
        );
        $rows = [];
        foreach (array_diff(array_unique($roles), $has) as $roleId) {
            $rows[] = [
                'role_id' => (int)$roleId,
                'resource_id' => self::PARENT,
                'privileges' => null,
                'permission' => 'allow',
            ];
        }
        if ($rows !== []) {
            $connection->insertMultiple($table, $rows);
        }

        return $this;
    }

    /**
     * Patches this one depends on.
     *
     * @return string[]
     */
    public static function getDependencies(): array
    {
        // The resources are renamed first: this patch looks for DuoLabs_LeggerioReports::speed.
        return [RenameAclResources::class];
    }

    /**
     * Aliases of the patch.
     *
     * @return string[]
     */
    public function getAliases(): array
    {
        return [\DuoLabs\Reports\Setup\Patch\Data\GrantMenuParentToSpeedRoles::class];
    }
}
