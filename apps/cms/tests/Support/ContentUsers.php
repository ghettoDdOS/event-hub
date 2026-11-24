<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class ContentUsers
{
    private array $ids = [];

    public function account(string $role): array
    {
        $login = 'eh_content_' . bin2hex(random_bytes(8));
        $password = bin2hex(random_bytes(20)) . 'aA1!';
        $group = in_array($role, ['marketer', 'organizer'], true) ? (int) \CGroup::GetIDByCode('eventhub_content_' . $role) : 0;
        $id = (int) (new \CUser())->Add([
            'LOGIN' => $login, 'EMAIL' => $login . '@example.test', 'ACTIVE' => 'Y',
            'PASSWORD' => $password, 'CONFIRM_PASSWORD' => $password, 'GROUP_ID' => $group > 2 ? [$group] : [],
        ]);
        if ($id <= 0) {
            throw new \RuntimeException('Content role fixture account creation failed');
        }
        $this->ids[] = $id;
        return ['id' => $id, 'login' => $login, 'password' => $password, 'group' => $group];
    }

    public function as(array $account, callable $action): mixed
    {
        if ($GLOBALS['USER']->Login($account['login'], $account['password']) !== true) {
            throw new \RuntimeException('Content role fixture login failed');
        }
        try {
            return $action();
        } finally {
            self::administrator();
        }
    }

    public static function administrator(): void
    {
        if ($GLOBALS['USER']->Login(getenv('CMS_ADMIN_LOGIN'), getenv('CMS_ADMIN_PASSWORD')) !== true) {
            throw new \RuntimeException('Content fixture cannot restore administrator session');
        }
    }

    public function close(): void
    {
        self::administrator();
        foreach ($this->ids as $id) {
            \Bitrix\Main\Application::getConnection()->queryExecute("DELETE FROM b_eventhub_content_organizer_binding WHERE CMS_USER_ID=$id");
            if (!\CUser::Delete($id)) {
                throw new \RuntimeException('Content role fixture cleanup failed');
            }
        }
        $this->ids = [];
    }
}
