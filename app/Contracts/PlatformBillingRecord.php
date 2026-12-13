<?php

namespace App\Contracts;

/**
 * What the platform bills a tenant. It carries a tenant_id but is the platform's own record, so
 * its activity only ever appears in the admin Audit Log.
 */
interface PlatformBillingRecord extends PlatformAudited {}
