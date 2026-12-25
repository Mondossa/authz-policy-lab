<?php

declare(strict_types=1);

namespace App\Enums;

enum OrganizationRole: string
{
    case OrgOwner = 'org_owner';
    case OrgAdmin = 'org_admin';
    case Member = 'member';
    case Auditor = 'auditor';
    case Viewer = 'viewer';
}
