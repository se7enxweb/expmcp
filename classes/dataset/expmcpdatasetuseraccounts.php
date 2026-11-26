<?php
/**
 * Creates synthetic test accounts in the target of a dataset import.
 *
 * User accounts of the source are never exported. The rule file's
 * [Import] TestUser[]=login;group-node;password defines the accounts that
 * exist after the import; they are created here, below a user group that is
 * part of the dataset. The account creation is lifted from
 * expMcpUserTool::create(): the password is hashed with the configured
 * [UserSettings] HashType, the object is a [UserSettings] UserClassID object,
 * and the ezuser attribute carries login|email|hash|hashtype.
 *
 * All kernel access goes through a gateway object (expMcpDatasetUserKernel
 * by default), so the rules here - idempotency by login, user groups only,
 * password handling - are testable without a kernel.
 *
 * The password is never logged, never returned and never part of an error
 * text; results carry ids only.
 *
 * Test users are meant for development and test targets. A password must
 * have at least MIN_PASSWORD_LENGTH characters, must not be the login and
 * must not be one of the commonly used ones (COMMON_PASSWORDS), on top of
 * what the kernel asks ([UserSettings] MinPasswordLength).
 */
class expMcpDatasetUserAccounts
{
    const MIN_PASSWORD_LENGTH = 12;

    /**
     * Common passwords, refused whatever the kernel says: compared in lower
     * case and without trailing digits and punctuation ("Password123!").
     */
    const COMMON_PASSWORDS = array(
        'password', 'passwort', 'changeme', 'letmein', 'welcome', 'willkommen', 'administrator', 'admin', 'publish',
        'qwertz', 'qwerty', 'qwertzuiop', 'qwertyuiop', 'abcdefghijkl', 'testtesttest', 'test', 'secret', 'geheim',
        'sommer', 'summer', 'winter', 'trustno1', 'iloveyou', 'monkey', 'dragon', 'master', 'login', 'user',
    );

    /** @var object */
    private $kernel;

    /**
     * @param object|null $kernel gateway; null selects the real kernel one
     */
    public function __construct( $kernel = null )
    {
        $this->kernel = $kernel !== null ? $kernel : new expMcpDatasetUserKernel();
    }

    /**
     * @param string $login
     * @param int $groupNodeId node of the user group (target id)
     * @param string $password plain text, hashed before it is stored
     * @param array $options update_password (bool, default false),
     *                       owner_id (int, creator of the object)
     * @return array {status: created|existing, user_id: int, node_id: int|null}
     * @throws InvalidArgumentException on a refused login, group or password
     * @throws RuntimeException when the kernel fails to store the account
     */
    public function create( $login, $groupNodeId, $password, array $options = array() )
    {
        $login       = trim( (string)$login );
        $groupNodeId = (int)$groupNodeId;
        $password    = (string)$password;

        if ( $login === '' )
        {
            throw new InvalidArgumentException( 'A test user needs a login.' );
        }
        if ( $password === '' )
        {
            throw new InvalidArgumentException( "Test user '{$login}' has an empty password." );
        }

        $reason = $this->kernel->loginRejection( $login );
        if ( $reason !== null )
        {
            throw new InvalidArgumentException( "Login '{$login}' is refused: {$reason}" );
        }

        if ( $groupNodeId <= 0 || !$this->kernel->isUserGroupNode( $groupNodeId ) )
        {
            throw new InvalidArgumentException( "Node {$groupNodeId} is not a user group; test user '{$login}' is not created." );
        }

        $existing = $this->kernel->findByLogin( $login );
        if ( $existing !== null )
        {
            if ( !empty( $options['update_password'] ) )
            {
                $this->checkPassword( $login, $password );
                $this->kernel->setPassword( (int)$existing['user_id'], $login, $password );
            }
            return array(
                'status'  => 'existing',
                'user_id' => (int)$existing['user_id'],
                'node_id' => $existing['node_id'] === null ? null : (int)$existing['node_id'],
            );
        }

        $this->checkPassword( $login, $password );

        $created = $this->kernel->createAccount(
            $login,
            $login . '@example.invalid',
            'Test',
            $login,
            $password,
            $groupNodeId,
            isset( $options['owner_id'] ) ? (int)$options['owner_id'] : 14
        );

        return array(
            'status'  => 'created',
            'user_id' => (int)$created['user_id'],
            'node_id' => $created['node_id'] === null ? null : (int)$created['node_id'],
        );
    }

    /**
     * Why a test user password is refused before the kernel is asked, or
     * null. Fixed wording; never names the password. Kernel-free.
     *
     * @return string|null
     */
    public static function weakPasswordReason( $login, $password )
    {
        $password = (string)$password;
        if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $password, 'UTF-8' ) : strlen( $password ) ) < self::MIN_PASSWORD_LENGTH )
        {
            return 'shorter than ' . self::MIN_PASSWORD_LENGTH . ' characters';
        }
        $lower = strtolower( $password );
        if ( $lower === strtolower( trim( (string)$login ) ) )
        {
            return 'equal to the login';
        }
        $base = rtrim( $lower, "0123456789!?.,;:-_+*#@$%&/()=~ " );
        if ( in_array( $lower, self::COMMON_PASSWORDS, true ) || in_array( $base, self::COMMON_PASSWORDS, true )
             || ctype_digit( $lower ) || $base === strtolower( trim( (string)$login ) ) )
        {
            return 'a commonly used password';
        }
        if ( count( array_unique( str_split( $lower ) ) ) < 4 )
        {
            return 'too few different characters';
        }
        return null;
    }

    private function checkPassword( $login, $password )
    {
        $weak = self::weakPasswordReason( $login, $password );
        if ( $weak !== null )
        {
            throw new InvalidArgumentException( "Password of test user '{$login}' is refused: {$weak}" );
        }
        $reason = $this->kernel->passwordRejection( $password );
        if ( $reason !== null )
        {
            // The reason is fixed wording and never names the password.
            throw new InvalidArgumentException( "Password of test user '{$login}' is refused: {$reason}" );
        }
    }
}

/**
 * The kernel side of expMcpDatasetUserAccounts. Not used by the unit tests.
 */
class expMcpDatasetUserKernel
{
    public function loginRejection( $login )
    {
        $errorText = '';
        if ( !eZUser::validateLoginName( $login, $errorText ) )
        {
            return 'rejected by [UserSettings] UserNameValidationRegex';
        }
        return null;
    }

    public function passwordRejection( $password )
    {
        if ( !eZUser::validatePassword( $password ) )
        {
            return 'shorter than [UserSettings] MinPasswordLength';
        }
        if ( strtolower( $password ) === 'password' )
        {
            return 'the kernel rejects this password';
        }
        return null;
    }

    public function isUserGroupNode( $nodeId )
    {
        $node = eZContentObjectTreeNode::fetch( (int)$nodeId );
        if ( !$node instanceof eZContentObjectTreeNode )
        {
            return false;
        }
        $object = $node->attribute( 'object' );
        if ( !$object instanceof eZContentObject )
        {
            return false;
        }
        $ini     = eZINI::instance();
        $groupId = $ini->hasVariable( 'UserSettings', 'UserGroupClassID' )
            ? (int)$ini->variable( 'UserSettings', 'UserGroupClassID' ) : 3;
        return (int)$object->attribute( 'contentclass_id' ) === $groupId;
    }

    /**
     * @return array|null {user_id, node_id}
     */
    public function findByLogin( $login )
    {
        $user = eZUser::fetchByName( $login );
        if ( !$user instanceof eZUser )
        {
            return null;
        }
        $id     = (int)$user->attribute( 'contentobject_id' );
        $object = eZContentObject::fetch( $id );
        $node   = $object instanceof eZContentObject ? $object->attribute( 'main_node' ) : null;
        return array(
            'user_id' => $id,
            'node_id' => $node instanceof eZContentObjectTreeNode ? (int)$node->attribute( 'node_id' ) : null,
        );
    }

    public function setPassword( $userId, $login, $password )
    {
        $result = eZUserOperationCollection::password( (int)$userId, $password );
        if ( !is_array( $result ) || ( isset( $result['status'] ) ? $result['status'] : false ) !== true )
        {
            throw new RuntimeException( "The kernel refused to change the password of account {$userId}." );
        }
        eZUser::purgeUserCacheByUserId( (int)$userId );
    }

    /**
     * @return array {user_id, node_id}
     */
    public function createAccount( $login, $email, $firstName, $lastName, $password, $groupNodeId, $ownerId )
    {
        $ini   = eZINI::instance();
        $class = $ini->hasVariable( 'UserSettings', 'UserClassID' )
            ? eZContentClass::fetch( (int)$ini->variable( 'UserSettings', 'UserClassID' ) ) : null;
        if ( !$class instanceof eZContentClass )
        {
            throw new RuntimeException( '[UserSettings] UserClassID names no loadable content class.' );
        }

        $accountIdentifier = null;
        $attributeNames    = array();
        foreach ( $class->fetchAttributes() as $attribute )
        {
            $attributeNames[] = (string)$attribute->attribute( 'identifier' );
            if ( $accountIdentifier === null && (string)$attribute->attribute( 'data_type_string' ) === 'ezuser' )
            {
                $accountIdentifier = (string)$attribute->attribute( 'identifier' );
            }
        }
        if ( $accountIdentifier === null )
        {
            throw new RuntimeException( 'The user class has no attribute of datatype ezuser.' );
        }

        $hashType = eZUser::hashType();
        $hash     = eZUser::createHash( $login, $password, eZUser::site(), $hashType );
        if ( $hash === false )
        {
            throw new RuntimeException( 'Could not hash the password: [UserSettings] HashType is not supported.' );
        }

        $attributes = array( $accountIdentifier => implode( '|', array(
            $login, $email, $hash, eZUser::passwordHashTypeName( $hashType ),
        ) ) );
        if ( in_array( 'first_name', $attributeNames, true ) )
        {
            $attributes['first_name'] = $firstName;
        }
        if ( in_array( 'last_name', $attributeNames, true ) )
        {
            $attributes['last_name'] = $lastName;
        }

        $object = eZContentFunctions::createAndPublishObject( array(
            'parent_node_id'   => (int)$groupNodeId,
            'class_identifier' => (string)$class->attribute( 'identifier' ),
            'creator_id'       => (int)$ownerId,
            'attributes'       => $attributes,
        ) );
        if ( !$object instanceof eZContentObject )
        {
            throw new RuntimeException( "Publishing the account of test user '{$login}' failed." );
        }

        $userId = (int)$object->attribute( 'id' );
        if ( !eZUser::fetch( $userId ) instanceof eZUser )
        {
            throw new RuntimeException( "Object {$userId} was published but carries no account row." );
        }
        if ( !eZUserSetting::fetch( $userId ) instanceof eZUserSetting )
        {
            eZUserSetting::create( $userId, 1 )->store();
        }
        eZUser::purgeUserCacheByUserId( $userId );

        $mainNode = $object->attribute( 'main_node' );
        return array(
            'user_id' => $userId,
            'node_id' => $mainNode instanceof eZContentObjectTreeNode ? (int)$mainNode->attribute( 'node_id' ) : null,
        );
    }
}
