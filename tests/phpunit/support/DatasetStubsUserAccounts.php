<?php
/**
 * Fake kernel gateway for the test user account tests. Own name, no kernel
 * class name.
 */

declare(strict_types=1);

if (!class_exists('expMcpDatasetFakeUserKernel', false)) {
    final class expMcpDatasetFakeUserKernel
    {
        /** @var array<string, array{user_id:int,node_id:?int}> */
        public array $accounts = [];
        /** @var int[] */
        public array $groups = [];
        /** @var array<int, array> */
        public array $created = [];
        /** @var array<int, string> user_id => password */
        public array $passwords = [];
        public int $nextId = 500;
        public string $loginRegex = '/^[A-Za-z0-9_.@-]+$/';
        public int $minPassword = 3;

        public function loginRejection($login)
        {
            return preg_match($this->loginRegex, $login) ? null : 'rejected by UserNameValidationRegex';
        }

        public function passwordRejection($password)
        {
            if (strlen($password) < $this->minPassword) {
                return 'shorter than MinPasswordLength';
            }
            return null;
        }

        public function isUserGroupNode($nodeId)
        {
            return in_array((int)$nodeId, $this->groups, true);
        }

        public function findByLogin($login)
        {
            return $this->accounts[$login] ?? null;
        }

        public function setPassword($userId, $login, $password)
        {
            $this->passwords[(int)$userId] = $password;
        }

        public function createAccount($login, $email, $firstName, $lastName, $password, $groupNodeId, $ownerId)
        {
            $id = $this->nextId++;
            $this->created[] = compact('login', 'email', 'firstName', 'lastName', 'groupNodeId', 'ownerId') + ['user_id' => $id];
            $this->passwords[$id] = $password;
            $this->accounts[$login] = ['user_id' => $id, 'node_id' => $id + 1000];
            return ['user_id' => $id, 'node_id' => $id + 1000];
        }
    }
}
