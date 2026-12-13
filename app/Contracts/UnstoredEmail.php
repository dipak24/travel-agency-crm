<?php

namespace App\Contracts;

/**
 * An email whose content must not be kept in the communication log: it carries an account or
 * confirmation link, or an attachment. Such an email can't be resent from the log.
 */
interface UnstoredEmail {}
