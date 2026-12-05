<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Dev\Smoke\SealProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Widget\Key;

/**
 * 控件稳定身份 `Key::same()` —— 元素 diff 的复用判据源（原 tools/smoke.php「⑪ Key」段）。
 *
 * ## 为什么必须有自己的测试
 *
 * `Key::same()` 是 §12.3 身份口径的**唯一真相**：`Each` 与 `Element` 都按它决定复用，
 * `EachTest` 里那条「'1' 与 1 不算重复」也明确写「与 `Key::same` 同口径」—— 可判据源
 * 自己此前只在 smoke 里被测，没有单元测试。判据源没有牙，依赖它的判据会一起假绿。
 *
 * ## 借鉴与排坑
 *
 * React 的 `key` 是 reconciliation 的身份锚，`key='1'` 与 `key={1}` 是两个不同键；
 * Flutter 的 `ValueKey` / `ObjectKey` 同样区分按值比较与按对象身份比较。这里 `Key`
 * 是值对象，`same()` 用 `===` 而不是 `==`，**不做类型互转**。
 * ★ 最容易被人「优化」掉的就是这条：把 `===` 改成 `==` 看着更宽容，实则让
 *   `children([1, '1'])` 的重排误复用同一个 State —— 状态串到别的控件上，且不抛错。
 *   所以类型不互转单列一条判据，不并进「异值不同身份」。
 *
 * `key()` 走 `mutate()` 那条是量具自证：Seal-on-Mount 之后 mutate 必须响亮失败，
 * 前提是先证明 `key()` 真的是 mutate 路径（返回同一实例），否则探针的触点是假的。
 */
final class KeyTest extends SmokeTestCase
{
    public function testSameIsValueIdentityWithoutTypeCoercion(): void
    {
        check('Key · 同值即同一身份', Key::same(new Key(7), new Key(7)));
        check('Key · 异值即不同身份', !Key::same(new Key(7), new Key(8)));
        check('Key · 1 与 "1" 不等（不做类型互转）', !Key::same(new Key(1), new Key('1')));
        check('Key · 双方都没有 ⇒ 可复用（位置相同）', Key::same(null, null));
        check('Key · 一方有一方没有 ⇒ 不复用', !Key::same(new Key(1), null));

        $this->flushChecks();
    }

    public function testKeySetterIsMutatePath(): void
    {
        $probe = new SealProbe();
        check('Key · 默认无 Key ⇒ 身份由位置决定', $probe->identity() === null);
        $probe->key(7);
        check('Key · key() 之后拿到值对象', $probe->identity()?->value === 7);
        check('Key · key() 走 mutate()（返回同一实例）', $probe->key(7) === $probe);

        $this->flushChecks();
    }
}
