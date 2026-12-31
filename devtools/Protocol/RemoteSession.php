<?php
declare(strict_types=1);

namespace Drift\DevTools\Protocol;

use Drift\DevTools\Debug\InputScript;
use Drift\DevTools\Debug\RecordOptions;
use Drift\DevTools\Debug\Script;
use Drift\DevTools\Session\Session;
use Drift\Input\InputEvent;

/**
 * 另一个进程里的会话，接到本地来用。
 *
 * ## 它是 `DebugSession` 的镜像，不是另一种东西
 *
 * 方法、参数、返回值的形状与 {@see \Drift\DevTools\App\DebugSession} 逐一对齐（同一对接口
 * {@see Session}）。这不是巧合，是要求：消费者——重放循环、
 * 报告组装、将来的面板——只写一份，换执行器不需要改一行。判据也由此而来：
 * **同样的动作，本地跑与远端跑，读回来的值必须逐值相同**。
 *
 * ## 一次驱动，多次追问
 *
 * 这才是引入传输的真实理由。没有它时，每个问题都要重跑一遍页面（挂载 + 几百帧），
 * 而两次运行的时间戳、异步交付顺序本来就不保证相同 —— "为什么这一帧慢"和
 * "为什么这棵树重建了"取自两次不同的运行，合起来就是拼凑的证据。留在宿主里，
 * 十几次查询都对着**同一次运行**。
 *
 * ## 不做什么
 *
 * 不重连、不缓存、不批量。管道断了就是断了：`read()` 返回 `null` 时抛
 * {@see ProtocolError}，调用方要么重开宿主，要么放弃 —— 静默重发会让"发了两遍"
 * 变成一条**推了两帧**的会话，而报告看不出来。
 *
 * ## 事件是同一条管道上的第二种消息形状（A80）
 *
 * 判别只看顶层：有 `id`（整数）是**响应**，有 `event`（字符串）是**事件**，
 * 两个都没有就是 `bad_response` —— 顺序错乱是硬故障，不能猜。
 *
 * 难点在"发一条等一条"这个同步形状：`call()` 等的是某条响应，而事件可以在任意
 * 时刻插进来。所以 `call()` 读到的若不是自己的响应，就先收进缓冲再继续读；缓冲
 * **有界**（{@see self::MAX_PENDING_EVENTS}），满了丢最旧的并计数 —— 事件是旁路，
 * 旁路不能把主路撑爆（A79 同一条教训）。丢了多少由 {@see self::droppedEvents()}
 * 报出来，不静默。
 *
 * @api
 */
final class RemoteSession implements Session
{
    /**
     * 缓冲上限。
     *
     * 事件是旁路：客户端不取它，主路（`call()`）也必须照常工作。所以缓冲有界，
     * 满了丢最旧的。256 的依据是一帧几十字节 ⇒ 上限约 16KB，而一次查询往返
     * 期间最多攒下几十条 —— 撞到上限只可能是"根本没人取"，那时丢旧的正合适。
     */
    private const int MAX_PENDING_EVENTS = 256;

    private int $seq = 0;

    private int $lastFrameId = 0;

    /** 宿主进程号；`open` 之后才有。 */
    private ?int $hostPid = null;

    private bool $opened = false;

    private bool $closed = false;

    /** 帧是不是这个宿主自己推的（`attach` 才知道）；没接过为 `null`。 */
    private ?bool $driven = null;

    /**
     * 这个会话的 `t` 来自真窗口墙钟还是脚本（A57）。
     * `null` = 宿主没说（老版本）；`true` = live、不可重放。
     */
    private ?bool $live = null;

    /** 宿主在能力发现里报的版本；`null` = 没问过，不猜。 */
    private ?int $peerProtocol = null;

    /**
     * 收到但还没被取走的事件，按到达顺序。
     *
     * @var list<array{event: string, seq: int, data: array<array-key, mixed>}>
     */
    private array $pendingEvents = [];

    /** 因为缓冲满了被丢掉的条数。只增，不清零 —— 它是"你漏看了东西"的证据。 */
    private int $droppedEvents = 0;

    public function __construct(private readonly Transport $transport)
    {
    }

    /**
     * 问宿主的版本与能力；**open 之前就能问**。
     *
     * 老宿主没有这个动词，会回 `unknown_method` —— 那是明确的不支持，不是
     * "没有能力"，调用方别把异常吞成空目录。新宿主回执里的 `protocol` 会记到
     * {@see self::peerProtocol()}，后续每条消息都会带版本号。
     *
     * @return array<array-key, mixed>
     */
    public function capabilities(): array
    {
        $reply = $this->callObject(Methods::CAPABILITIES);
        $version = $reply['protocol'] ?? null;
        if (!\is_int($version) || !Capabilities::supports($version)) {
            throw new ProtocolError(
                ProtocolError::BAD_RESPONSE,
                '能力发现回执的 protocol 不是支持的整数版本',
            );
        }
        $this->peerProtocol = $version;

        return $reply;
    }

    /** 宿主报的协议版本；没问过为 `null`，不猜。 */
    public function peerProtocol(): ?int
    {
        return $this->peerProtocol;
    }

    /**
     * 让宿主建应用、挂表面、开会话。
     *
     * 脚本在这里就交上去（目标 + 视口 + 环境），因为"怎么造这一页"完全由它决定；
     * 随后的 `frame` / `input` / `effect` 只是照着脚本推进，不必每条再带一遍目标。
     *
     * @return float 挂载墙钟毫秒（与本地 `attach()` 同口径）
     */
    public function open(Script $script, ?RecordOptions $options = null): float
    {
        if ($this->opened) {
            throw new \LogicException('这个远端会话已经打开过：一个宿主进程只服务一次运行');
        }
        $this->opened = true;

        $params = ['script' => $script->toArray()];
        if ($options !== null) {
            $params['options'] = $options->toManifest();
        }
        $result = $this->callObject(Methods::OPEN, $params);
        $mount = $result['mountMs'] ?? null;
        if (!\is_int($mount) && !\is_float($mount)) {
            throw new ProtocolError(ProtocolError::BAD_RESPONSE, 'open 的响应缺少 mountMs');
        }
        $this->hostPid = \is_int($result['pid'] ?? null) ? $result['pid'] : null;
        $this->driven = \is_bool($result['driven'] ?? null) ? $result['driven'] : null;
        $this->live = \is_bool($result['live'] ?? null) ? $result['live'] : null;

        return (float) $mount;
    }

    /**
     * 接上宿主里**已经在跑**的会话，不重建应用。返回末帧号（观察者游标的起点）。
     *
     * 与 {@see self::open()} 同一个方法名会更好看，但两者的前置条件相反：`open` 要求
     * 宿主上还没有会话，`attach` 要求已经有。合成一个方法就得靠"带没带 script"分支，
     * 而那种分支的错误表现是"本来想接上，结果把别人的会话重建了"。
     *
     * @throws ProtocolError `unauthorized`（令牌不对）/ `not_open`（宿主上没有会话可接）
     */
    public function attach(string $token): int
    {
        if ($this->opened) {
            throw new \LogicException('这个远端会话已经打开过：一个宿主进程只服务一次运行');
        }
        $this->opened = true;

        $result = $this->callObject(Methods::OPEN, ['token' => $token]);
        $this->hostPid = \is_int($result['pid'] ?? null) ? $result['pid'] : null;
        $this->driven = \is_bool($result['driven'] ?? null) ? $result['driven'] : null;
        // 老宿主没这个字段 ⇒ null，不当成 false：不知道就是不知道。
        $this->live = \is_bool($result['live'] ?? null) ? $result['live'] : null;
        if (\is_int($result['lastFrame'] ?? null)) {
            $this->lastFrameId = $result['lastFrame'];
        }

        return $this->lastFrameId;
    }

    /**
     * 帧是不是这个宿主自己推的。
     *
     * `true` ⇒ 别发 `frame`（会被拒），要单步用 {@see self::resume()}
     * 带 `frames: 1`。`false` ⇒ 自己推。`null` ⇒ 没 attach 过，不知道。
     */
    public function driven(): ?bool
    {
        return $this->driven;
    }

    /**
     * `true` = 真窗口的墙钟时间线，**不可重放**（A57）。
     * `false` = 脚本驱动；`null` = 宿主没说（老版本或没接过）。
     */
    public function live(): ?bool
    {
        return $this->live;
    }

    /** `live()` 的反面；老宿主没说时也是 `null`，不猜。 */
    public function replayable(): ?bool
    {
        return $this->live === null ? null : !$this->live;
    }

    /**
     * 让自走的宿主停一下。回执与 `query('state')` 同形。
     *
     * @return array<array-key, mixed>
     *
     * @throws ProtocolError `not_applicable`（这个宿主不由自己推帧）
     */
    public function pause(): array
    {
        return $this->callObject(Methods::PAUSE);
    }

    /**
     * 继续跑；`$frames` 给了就只走这么多帧（`1` = 单步），走完回 `paused` + `reason=step`。
     *
     * 单步不在这里给时间戳：推进的是**脚本自己的下一帧**，而 `t` 属于脚本。
     * 客户端编一个 `t` 进来会在一条时间轴里插进另一条，而摘要比不出这件事。
     *
     * @return array<array-key, mixed>
     *
     * @throws ProtocolError `not_applicable`（不由自己推帧 / 已经 finished 或 crashed）
     */
    public function resume(?int $frames = null): array
    {
        return $this->callObject(Methods::RESUME, $frames === null ? [] : ['frames' => $frames]);
    }

    /**
     * 告诉宿主这次驱动结束了。只发"我因为 `--at=N` 停了"这个事实，
     * 状态名由宿主按唯一规则翻译 —— 客户端写状态等于让两边各有一套语义。
     */
    public function finish(?int $at = null): array
    {
        return $this->callObject(Methods::FINISH, $at === null ? [] : ['at' => $at]);
    }

    /** 跑这次会话的宿主进程号；没打开时为 `null`。 */
    public function hostPid(): ?int
    {
        return $this->hostPid;
    }

    /** @return float 整帧墙钟毫秒（由宿主量，与 `FrameClock` 同口径） */
    public function pump(float $timestampMs): float
    {
        $result = $this->callObject(Methods::FRAME, ['t' => $timestampMs]);
        $id = $result['id'] ?? null;
        $wall = $result['wall'] ?? null;
        if (!\is_int($id) || (!\is_int($wall) && !\is_float($wall))) {
            throw new ProtocolError(ProtocolError::BAD_RESPONSE, 'frame 的响应缺少 id / wall');
        }
        // 帧号由**宿主**给，客户端只记：自己数会与"容量裁剪""跳过 settle"这些事实错开。
        $this->lastFrameId = $id;

        return (float) $wall;
    }

    public function send(InputEvent $event, ?float $timestampMs = null): void
    {
        // 与脚本同一个编码：一条输入在管道上和一份脚本里必须是同一种形状，
        // 否则"录下来的"和"发出去的"会分两套，而差异只在跨进程时才显形。
        $this->call(Methods::INPUT, ['step' => InputScript::pack($event, $timestampMs)->toArray()]);
    }

    /**
     * @param array<string, scalar|null> $args
     *
     * @return mixed 宿主侧回调的返回值；只能是标量 / 数组 / null
     */
    public function effect(string $name, array $args = [], ?float $timestampMs = null): mixed
    {
        $params = ['name' => $name, 'args' => $args];
        if ($timestampMs !== null) {
            // 只在给了的情况下发：老宿主不认识 `t`，而缺省（null）与"用 lastT"
            // 在那边是同一件事，多发一个键只是让报文变长。
            $params['t'] = $timestampMs;
        }

        $result = $this->callObject(Methods::EFFECT, $params);

        return $result['value'] ?? null;
    }

    /**
     * 高亮一个节点（`0` = 清除）。与本地同一件事、同一个时刻口径。
     *
     * ★ 不在这里更新"当前高亮"的本地缓存：那是宿主里的事实，`query('highlight')`
     *   才有资格回答。客户端自己记一份，就会出现"宿主已经把高亮清掉了、客户端还
     *   以为在"这类两份真相 —— 而跨进程时这种偏差比本地更容易发生。
     */
    public function highlight(int $node, ?float $timestampMs = null): void
    {
        $params = ['node' => $node];
        if ($timestampMs !== null) {
            $params['t'] = $timestampMs;
        }

        $this->callObject(Methods::HIGHLIGHT, $params);
    }

    /**
     * 开 / 关检查器叠加层（覆盖式，`[]` = 全关）。
     *
     * 回执里的 `drawnFrame` 是**上屏**的帧号，可能停在上一次成功那帧 ——
     * 例如 `box-model` 开着但还没有选中节点。那不是错误，是要暴露的事实。
     *
     * @param list<string> $layers
     * @return array{layers: list<string>, drawnFrame: int|null, hud: array<string, mixed>, perf: array<string, mixed>, repaint: array{boxes: int, boundaries: int, rebuilt: int}}
     */
    public function inspect(array $layers): array
    {
        /** @var array{layers: list<string>, drawnFrame: int|null, hud: array<string, mixed>, perf: array<string, mixed>, repaint: array{boxes: int, boundaries: int, rebuilt: int}} */
        return $this->callObject(Methods::INSPECT, ['layers' => $layers]);
    }

    /**
     * 布防 / 撤防活窗口拾取（A58）。只对有真窗口的 live 宿主有意义。
     *
     * ★ 不在这里记"布防了没有"：那是桥的状态，客户端再存一份就会漂。回执是唯一
     *   事实来源，`armed=false` 时看 `reason` 决定是 `resume` 还是放弃。
     *
     * @return array{armed: bool, reason?: string}
     */
    public function pick(bool $enabled): array
    {
        $result = $this->callObject(Methods::PICK, ['enabled' => $enabled]);
        if (!\is_array($result)) {
            throw new ProtocolError(ProtocolError::BAD_RESPONSE, 'pick 的响应不是数组');
        }

        return $result;
    }

    public function query(string $name, array $args = []): array
    {
        $result = $this->call(Methods::QUERY, ['name' => $name, 'args' => $args]);
        if (!\is_array($result)) {
            throw new ProtocolError(ProtocolError::BAD_RESPONSE, "查询 {$name} 的响应不是数组");
        }

        return $result;
    }

    /**
     * 在活应用上求一个 PHP 表达式（dev 壳内省，不是证据）。
     *
     * 与 {@see self::query()} 分开：那个能对离线包复算、逐值相同；这个必须
     * 连着活宿主，宿主没开 `--allow-eval` 时回 `not_applicable`。
     *
     * @param int $node 可选节点 id；给了就在作用域里注入 `$node`（`0` = 不注入）
     *
     * @return array<string, mixed>
     *
     * @throws ProtocolError `not_applicable`（宿主没开 eval）/ `call_failed`（表达式抛错）
     */
    public function evaluate(string $expression, int $node = 0): array
    {
        $params = ['expression' => $expression];
        if ($node > 0) {
            $params['node'] = $node;
        }

        return $this->callObject(Methods::EVAL, $params);
    }

    public function lastFrameId(): int
    {
        return $this->lastFrameId;
    }

    /**
     * 关会话并关管道（宿主会在 `close` 之后退出）。
     *
     * 关闭阶段的异常**不上抛**：到这一步调用方已经没有补救动作，把"对端先死了"
     * 抛给报告组装只会让一次成功的运行以异常收尾。管道仍然会被关掉。
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        try {
            if ($this->opened) {
                $this->call(Methods::CLOSE);
            }
        } catch (\Throwable) {
            // 对端已经没了：要做的只有关管道。
        } finally {
            $this->transport->close();
        }
    }

    /**
     * 只断开，**不**关会话：接别人的会话时退出，不该把人家正在看的那次运行结束掉。
     *
     * 宿主发现这条通道没了只是把它从等待集合里摘掉；会话与录制都还在，下一个人
     * 随时可以再接上来（`CLOSE` 才是"这次运行到此为止"）。
     */
    public function detach(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->transport->close();
    }

    // ------------------------------------------------------------------ 事件

    /**
     * 取走已经收到的事件；**不做 I/O**，没有就回空数组。
     *
     * 与 {@see self::waitEvents()} 分开，是因为这两件事的调用场合相反：轮询式
     * 消费者（每帧调一次）要的是"现在有什么"，等一秒会把帧率变成宿主的帧率；
     * 而"等下一条"的消费者等得起。合成一个方法就得给 `timeout=0` 赋予
     * "不读"这个额外含义，那是拿参数值编码模式。
     *
     * @return list<array{event: string, seq: int, data: array<array-key, mixed>}>
     */
    public function events(): array
    {
        $out = $this->pendingEvents;
        $this->pendingEvents = [];

        return $out;
    }

    /**
     * 等最多 `$timeoutMs` 毫秒，回一条事件（若在这期间到了）。
     *
     * ## 管道上不等，直接回空
     *
     * `ProcessTransport` / `StdioTransport` 的 `readable()` 恒 `false`（Windows
     * 匿名管道不支持 `stream_select`），于是这里退化成"只取缓冲"。这是**正常
     * 路径**，不是降级警告：管道上的消费者本来就不该指望主动等（A80）。
     *
     * ## 读到响应就是故障
     *
     * 走到这里说明客户端手上没有在途请求（`call()` 是同步的），所以此刻到达的
     * 任何带 `id` 的消息都是别人请求的响应 —— 通道顺序已经不可信，继续读只会串味。
     *
     * @return list<array{event: string, seq: int, data: array<array-key, mixed>}>
     */
    public function waitEvents(int $timeoutMs): array
    {
        if ($this->pendingEvents !== []) {
            return $this->events();
        }
        if ($this->closed || !$this->transport->readable($timeoutMs)) {
            return [];
        }

        $line = $this->transport->read();
        if ($line === null) {
            // 对端关了。不当故障抛：下一条 `call()` 会给出 CLOSED，而那里才知道
            // 是"哪个动词等不到回执"，报错信息才具体。
            return [];
        }

        $message = Wire::decode($line);
        if (!isset($message['event'])) {
            throw new ProtocolError(
                ProtocolError::BAD_RESPONSE,
                '等事件却收到了响应（手上没有在途请求）：' . Wire::encode($message),
            );
        }
        $this->enqueueEvent($message);

        return $this->events();
    }

    /** 因为缓冲满而被丢掉的条数；非零意味着"有事件你没看"。 */
    public function droppedEvents(): int
    {
        return $this->droppedEvents;
    }

    /**
     * 校验事件信封并进缓冲；满了丢最旧的一条。
     *
     * 形状不对**抛**而不是忽略：通道上出现协议里没有的东西，说明两端版本已经
     * 分岔了，那时忽略只会让症状推迟到"某个数字不对"。
     *
     * @param array<array-key, mixed> $message
     */
    private function enqueueEvent(array $message): void
    {
        $name = $message['event'] ?? null;
        $seq = $message['seq'] ?? null;
        $data = $message['data'] ?? null;
        if (!\is_string($name) || !\is_int($seq) || !\is_array($data)) {
            throw new ProtocolError(
                ProtocolError::BAD_RESPONSE,
                '事件信封缺 event / seq / data：' . Wire::encode($message),
            );
        }
        if (!\in_array($name, Events::ALL, true)) {
            throw new ProtocolError(
                ProtocolError::BAD_RESPONSE,
                "事件 {$name} 不在协议目录里（" . \implode(' / ', Events::ALL) . '）',
            );
        }

        if (\count($this->pendingEvents) >= self::MAX_PENDING_EVENTS) {
            \array_shift($this->pendingEvents);
            ++$this->droppedEvents;
        }

        $this->pendingEvents[] = ['event' => $name, 'seq' => $seq, 'data' => $data];
    }

    // ------------------------------------------------------------------ 收发

    /**
     * 发一条、等一条，返回原始 `result`。
     *
     * @param array<array-key, mixed> $params
     */
    private function call(string $method, array $params = []): mixed
    {
        if ($this->closed) {
            throw new \LogicException('远端会话已关闭');
        }

        $id = ++$this->seq;
        // 每条消息都带版本。老宿主忽略信封上不认识的键，所以这不是硬握手；新宿主
        // 见到不认识的版本会明确拒绝（unsupported_version），而不是拿新字段猜语义。
        $this->transport->write(Wire::encode([
            'id' => $id,
            'method' => $method,
            'params' => $params,
            'protocol' => Capabilities::VERSION,
        ]));

        $line = $this->transport->read();
        if ($line === null) {
            throw new ProtocolError(ProtocolError::CLOSED, "等 {$method} 的响应时对端关掉了管道");
        }

        $message = Wire::decode($line);
        // 事件可以插在响应的前后任意位置（宿主推帧不受"谁在等什么"约束），
        // 所以这里只认"不是事件"的那条，其余按顺序进缓冲。
        while (isset($message['event'])) {
            $this->enqueueEvent($message);

            $line = $this->transport->read();
            if ($line === null) {
                throw new ProtocolError(ProtocolError::CLOSED, "等 {$method} 的响应时对端关掉了管道");
            }
            $message = Wire::decode($line);
        }

        if (($message['id'] ?? null) !== $id) {
            // 一条响应配错请求就说明通道上的顺序已经不可信，继续读下去只会串味。
            throw new ProtocolError(
                ProtocolError::BAD_RESPONSE,
                "响应的 id 不是 {$id}：" . Wire::encode($message),
            );
        }
        if (($message['ok'] ?? false) !== true) {
            $error = $message['error'] ?? [];
            throw new ProtocolError(
                \is_array($error) && \is_string($error['code'] ?? null) ? $error['code'] : ProtocolError::CALL_FAILED,
                \is_array($error) && \is_string($error['message'] ?? null) ? $error['message'] : '对端返回了失败但没有说明原因',
            );
        }

        return $message['result'] ?? null;
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return array<array-key, mixed>
     */
    private function callObject(string $method, array $params = []): array
    {
        $result = $this->call($method, $params);
        if (!\is_array($result)) {
            throw new ProtocolError(ProtocolError::BAD_RESPONSE, "{$method} 的响应不是对象");
        }

        return $result;
    }
}
