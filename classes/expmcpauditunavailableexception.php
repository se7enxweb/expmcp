<?php
/**
 * The audit trail could not record the start of a write. The write must not
 * run: a write that leaves no trace is refused.
 *
 * @copyright Copyright (C) 2026 the expmcp contributors.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
class expMcpAuditUnavailableException extends RuntimeException
{
}
