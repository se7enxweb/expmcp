<?php
/**
 * Import step 6: synthetic test users.
 *
 * Reads the rule file's [Import] TestUser[] entries from the import context
 * option 'TestUsers' (list of {login, group_node, password}, the shape of
 * expMcpDatasetRuleFile values key import.test_user), maps each group node
 * through the id allocator (the group must be part of the dataset) and
 * creates the account with expMcpDatasetUserAccounts.
 *
 * Test users are for development and test targets: the step warns once
 * that it created accounts, and refuses weak passwords
 * (expMcpDatasetUserAccounts::weakPasswordReason()).
 *
 * Counts and warnings carry logins and ids only, never a password.
 */
class expMcpDatasetStepUsers implements expMcpDatasetStep
{
    const STEP = 6;

    /** @var expMcpDatasetUserAccounts */
    private $accounts;

    public function __construct( $accounts = null )
    {
        $this->accounts = $accounts !== null ? $accounts : new expMcpDatasetUserAccounts();
    }

    /**
     * @param expMcpDatasetImportContext $c
     * @param int|float|null $budgetSeconds unused, a handful of accounts is quick
     * @return array {step, done, counts, warnings}
     */
    public function run( expMcpDatasetImportContext $c, $budgetSeconds = null )
    {
        $counts   = array( 'users_created' => 0, 'users_existing' => 0, 'users_skipped' => 0 );
        $warnings = array();

        $users = $c->option( 'TestUsers', array() );
        foreach ( is_array( $users ) ? $users : array() as $user )
        {
            $login = isset( $user['login'] ) ? (string)$user['login'] : '';
            $old   = isset( $user['group_node'] ) ? (int)$user['group_node'] : 0;

            $groupNode = $c->allocator()->newId( 'node', $old );
            if ( $groupNode === null && $c->isPreserve() )
            {
                $groupNode = $old;
            }
            if ( $groupNode === null )
            {
                $counts['users_skipped']++;
                $warnings[] = $this->warn( $c, 'testuser-group-missing',
                    'The user group of a test user is not part of the dataset.', $login, $old );
                continue;
            }

            try
            {
                $result = $this->accounts->create(
                    $login,
                    $groupNode,
                    isset( $user['password'] ) ? (string)$user['password'] : '',
                    array( 'owner_id' => $c->option( 'OwnerId', 14 ) )
                );
            }
            catch ( InvalidArgumentException $e )
            {
                $counts['users_skipped']++;
                // The exception text names login and rule, never the password.
                $warnings[] = $this->warn( $c, 'testuser-refused', 'A test user was refused.', $login, $groupNode );
                continue;
            }

            if ( $result['status'] === 'created' )
            {
                $counts['users_created']++;
                $c->count( 'users_created' );
            }
            else
            {
                $counts['users_existing']++;
                $c->count( 'users_existing' );
            }
        }

        if ( $counts['users_created'] > 0 )
        {
            $warnings[] = $this->warn( $c, 'testusers-created', 'Test users with known passwords were created; step 6 is meant for development and test targets only.',
                                       '', 0 );
        }

        return array( 'step' => self::STEP, 'done' => true, 'counts' => $counts, 'warnings' => $warnings );
    }

    private function warn( $c, $code, $message, $login, $nodeId )
    {
        $context = array( 'login' => $login, 'group_node' => (int)$nodeId );
        $c->warn( $code, $message, $context );
        return array( 'code' => $code, 'message' => $message, 'context' => $context );
    }
}
