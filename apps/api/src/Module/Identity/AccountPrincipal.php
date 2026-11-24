<?php

declare(strict_types=1);

namespace App\Module\Identity;

use Symfony\Component\Security\Core\User\UserInterface;

final readonly class AccountPrincipal implements UserInterface
{
    /**
     * @param non-empty-string       $id
     * @param non-empty-list<string> $roles
     */
    public function __construct(
        public string $id,
        public int $credentialVersion,
        private string $name,
        private bool $emailVerified,
        private array $roles,
        private bool $employee,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->id;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return array_map(static fn (string $role): string => 'ROLE_'.strtoupper($role), $this->roles);
    }

    /** @return array{accountId: string, name: string, emailVerified: bool, roles: non-empty-list<string>, employee: bool} */
    public function toArray(): array
    {
        return [
            'accountId' => $this->id,
            'name' => $this->name,
            'emailVerified' => $this->emailVerified,
            'roles' => $this->roles,
            'employee' => $this->employee,
        ];
    }
}
