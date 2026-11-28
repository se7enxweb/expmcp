<?php
/**
 * The audit trail could not record the start of a write. The write must not
 * run: a write that leaves no trace is refused.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
class expMcpAuditUnavailableException extends RuntimeException
{
}
