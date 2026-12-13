<?php

namespace App\Contracts;

/**
 * A record the platform itself manages. Changes to it belong in the admin Audit Log, unless a
 * tenant's own staff member made them (see App\Models\Activity).
 */
interface PlatformAudited {}
