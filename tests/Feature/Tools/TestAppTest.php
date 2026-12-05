<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Tools;

use Drift\App\Application;
use Drift\Dev\Smoke\App\LazyApplication;
use Drift\Dev\Smoke\App\ModalApplication;
use Drift\Dev\Smoke\App\SpinnerApplication;
use Drift\Dev\TestApp;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Rendering\Color;
use Drift\Widget\Element;
use Drift\Widget\SpinnerState;
use Drift\Widget\StatefulElement;
use Drift\Widget\Text;

/**
 * 测试夹具宿主 TestApp 自身的判据（原 tools/smoke.php「TestApp：无头挂载与选择器」段）。
 *
 * ## 为什么归到 Feature/Tools 而不是留在 smoke
 *
 * 这是**量具自检**：判的是 DSL 自己的 R1（查 Element 不查 Widget）、R2（选择器默认唯一）、
 * R4（帧必须显式 pump）、以及像素/动作动词是否真的被场景走通。它不是「应用能不能跑」的
 * 冒烟判据，却一直寄居在 5,000 行的业务脚本里 —— IDE 里找 TestApp 的测试要 grep 全文。
 * 本仓 `CheckReportTest` 已为量具自证定了归属（Feature/Tools），这里跟它做邻居。
 *
 * ## 借鉴与排坑
 *
 * pytest 的 `pytester`、Qt 的 qtestlib 自测都在自己的测试框架里跑，不塞进 e2e 脚本：
 * 量具的牙必须能被单独验证，否则依赖它的所有判据一起假绿。反例场景（`expect(false)` /
 * 无匹配 / 不唯一）就是这里的「变异自证」—— 它证明 DSL 会红，不只是会绿。
 *
 * 段内依赖完全自包含（两个闭包 + 场景表都在方法体里），不碰 `$probe` / `$settle`
 * 那类脚本级全局，也没有 `exit(3)` 子进程语义；`check()` 经 SmokeTestCase 转发，原段零改动。
 */
final class TestAppTest extends SmokeTestCase
{
    public function testScenarioHostRunsVerbsAndHasTeeth(): void
    {
        $lazyTextCount = static function (Application $app): int {
            $count = 0;
            $walk = static function (Element $el) use (&$walk, &$count): void {
                if ($el->widget() instanceof Text) {
                    ++$count;
                }
                $el->visitChildren($walk);
            };
            $root = $app->root();
            if ($root !== null) {
                $walk($root);
            }

            return $count;
        };
        $spinnerStep = static function (Application $app): int {
            $root = $app->root();
            if (!$root instanceof StatefulElement) {
                return -1;
            }
            $state = $root->state();

            return $state instanceof SpinnerState ? $state->step() : -1;
        };

        $testAppScenarios = [
            TestApp::scenario('虚拟列表：滚动前后都只造可见行')
                ->app(new LazyApplication())
                ->constraints(400.0, 200.0)
                ->pump(1)
                ->expect(
                    '树里的 Text < 20（500 行只造可见的）',
                    static fn(Application $a): bool => $lazyTextCount($a) < 20
                )
                // ★ `scroll()` 的单位是**格**：1 格 = 48px（`Application::WHEEL_NOTCH_PX`）。
                //   这个 48 是**设计值**，改了就该让这条断言红 —— 不是"跑出来再抄回去"。
                // ★ 滚轮是**带动画**的（`glideByAxis()`）⇒ 必须 `settle()` 跑到收口，
                //   `pump(1)` 只走一部分（那条"是滑过去不是闪现"由 phpunit 单独钉住）。
                ->scroll(1.0)
                ->settle()
                ->expect(
                    '滚轮真的改了偏移（1 格 = 48px）',
                    static fn(Application $a): bool => $a instanceof LazyApplication && $a->lazyState()?->offset() === 48.0
                )
                ->expect(
                    '滚动后仍然只造可见行',
                    static fn(Application $a): bool => $lazyTextCount($a) < 20
                ),
            TestApp::scenario('Spinner：没人调 tick，帧时钟自己推进')
                ->app(new SpinnerApplication())
                ->constraints(120.0, 120.0)
                ->pump(1)
                ->expect('首帧 step === 1（attach 走同一入口）', static fn(Application $a): bool => $spinnerStep($a) === 1)
                ->pump(2)
                ->expect('再跑两帧 ⇒ step === 3', static fn(Application $a): bool => $spinnerStep($a) === 3),
            TestApp::scenario('几何：滚动只动子盒偏移，不动视口盒')
                ->app(new LazyApplication())
                ->constraints(400.0, 200.0)
                ->pump(1)
                ->expectBox('LazyColumn', 0.0, 0.0, 400.0, 200.0)
                ->scroll(3.0)
                ->settle()
                ->expectBox('LazyColumn', 0.0, 0.0, 400.0, 200.0),

            // ★ 走通 `tap()` / `tapAt()` 的场景（TestApp 的纪律：动词没被场景走通过
            //   就不算实现）。这件事以前只能靠真机探针去抓像素猜
            //   （"中央有没有近白面板""右上角有没有墨迹"）—— 现在几步断言离线跑完。
            //   两条筛选器口径也在这里钉住：`#key` 与**浮层里的**类名（模态在浮层，
            //   不在 `root()` 子树里 —— 走漏了会报"一个都没匹配到"，像极了"模态没开"）。
            TestApp::scenario('模态：点按钮开 → 点 X 关 → 再开 → 点遮罩关')
                ->app(new ModalApplication())
                ->constraints(480.0, 360.0)
                ->pump(1)
                ->expect(
                    '起点没开（槽位空）',
                    static fn(Application $a): bool => $a instanceof ModalApplication && !$a->isModalOpen()
                )
                ->tap('#open')
                ->pump(1)
                ->expect(
                    '点「打开模态」⇒ 命令派发 + 模态开',
                    static fn(Application $a): bool => $a instanceof ModalApplication
                        && $a->seen === ['modal.open'] && $a->isModalOpen()
                )
                ->expectBox('ModalHost', 0.0, 0.0, 480.0, 360.0)
                // 像素独有判据（树/命令都答不了"遮罩真的画了吗"）：右下角在面板外、
                // 也不在任何按钮上 ⇒ 开模态时必是遮罩色。`Color(0,0,0,90)` 压白底
                // 的合成结果是 `255 - 90 = 165` 灰（alpha 直接等于"减掉多少亮度"，
                // 所以这里正好是整数，没有取整误差）。
                ->expectPixel(470.0, 350.0, new Color(165, 165, 165))
                ->tap('IconButton')
                ->pump(1)
                ->expect(
                    '点右上角 X ⇒ 模态真关 + 槽位清空',
                    static fn(Application $a): bool => $a instanceof ModalApplication
                        && !$a->isModalOpen() && $a->modal() === null
                )
                // 同一点回到白底 —— 这条才是真机探针判据 ④「遮罩区亮度恢复」
                // 的离线等价物：只断言"模态状态变了"查不出"遮罩层没跟着撤"。
                ->expectPixel(470.0, 350.0, new Color(255, 255, 255))
                ->tap('#open')
                ->pump(1)
                ->tapAt(5.0, 5.0)
                ->pump(1)
                ->expect(
                    '点遮罩 ⇒ 关且吞掉这次按下（没穿透到背景按钮）',
                    static fn(Application $a): bool => $a instanceof ModalApplication
                        && !$a->isModalOpen() && $a->seen === ['modal.open', 'modal.open']
                ),
        ];

        foreach ($testAppScenarios as $scenario) {
            $result = $scenario->run();
            check(
                'TestApp · ' . $result['name'] . '（' . $result['passed'] . ' 条断言）',
                $result['failed'] === 0,
                implode(' ｜ ', $result['failures'])
            );
        }

        // 反例：宿主自己也得会红
        $testAppNegative = TestApp::scenario('反例：假谓词 / 无匹配 / 不唯一')
            ->app(new LazyApplication())
            ->constraints(400.0, 200.0)
            ->pump(1)
            ->expect('故意假', static fn(Application $a): bool => false)
            ->expectBox('NoSuchWidget', 0.0, 0.0, 1.0, 1.0)
            ->expectBox('Text', 0.0, 0.0, 1.0, 1.0)
            ->run();
        check(
            'TestApp · 反例：假谓词 + 选择器无匹配 + 选择器不唯一都记失败（R2 与 G2 都有牙）',
            $testAppNegative['failed'] === 3 && $testAppNegative['passed'] === 0,
            'failed=' . $testAppNegative['failed'] . ' ｜ ' . implode(' ｜ ', $testAppNegative['failures'])
        );

        $this->flushChecks();
    }
}
