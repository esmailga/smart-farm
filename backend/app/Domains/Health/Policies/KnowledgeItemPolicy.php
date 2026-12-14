<?php

namespace App\Domains\Health\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Catalogue\Policies\CatalogueItemPolicy;

/**
 * Symptoms and conditions in the health knowledge base. Everyone in an organization can
 * read them; owners, farm managers, doctors and engineers add their own entries and
 * customise global ones. Only platform admins change global entries.
 */
class KnowledgeItemPolicy extends CatalogueItemPolicy
{
    protected function managePermission(): Permission
    {
        return Permission::KnowledgeBaseManage;
    }
}
