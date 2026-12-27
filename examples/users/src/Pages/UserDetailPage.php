<?php
declare(strict_types=1);

namespace App\Users\Pages;

use Drift\Geometry\EdgeInsets;
use Drift\Widget\BuildContext;
use Drift\Widget\Button;
use Drift\Widget\Column;
use Drift\Widget\Dock;
use Drift\Widget\StatelessWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

use App\Users\Store\User;
use App\Users\Store\UserStore;

/**
 * 用户详情页：由 `UserDetailRoute` 的强类型 `userId` 构造。
 *
 * 路由参数不藏在全局 Store、也不走字符串 `args` 包 —— 它就在路由值对象里，
 * 随导航栈一起存档、随返回栈一起恢复；`PageHostState` 按 `route->key()`
 * 缓存，不同用户的详情页互不串台。
 */
final class UserDetailPage extends StatelessWidget
{
    public function __construct(
        private readonly UserStore $users,
        private readonly int $userId,
    ) {
        parent::__construct();
    }

    public static function make(UserStore $users, int $userId): self
    {
        return new self($users, $userId);
    }

    public function build(BuildContext $ctx): Widget
    {
        $user = $this->findUser();

        return Dock::make()->top(
            Column::make()->spacing(12)->padding(EdgeInsets::all(24.0))->children([
                Text::make('用户详情')->title(),
                $user === null
                    ? Text::make('用户 #' . $this->userId . ' 不存在')->error()
                    : Column::make()->spacing(8)->children([
                        Text::make('编号：' . $user->id)->body(),
                        Text::make('姓名：' . $user->name)->body(),
                        Text::make('邮箱：' . $user->email)->caption(),
                    ]),
                Button::primary('返回列表')->command('nav.back'),
            ])
        );
    }

    private function findUser(): ?User
    {
        foreach ($this->users->rows() as $user) {
            if ($user->id === $this->userId) {
                return $user;
            }
        }

        return null;
    }
}
