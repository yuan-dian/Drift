<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 已归一化的**平台→应用**事件，是 `InputSource::poll()` 的唯一返回类型。
 *
 * ★ 名字里的"输入"偏窄：队列里还有主题变更 / 关闭请求 / 失活 —— 它们同样是平台
 *   推过来、同样要在帧边界派发，所以共用一条队列。改名留到有第二个入口时（现在
 *   只有 `InputSource` 一个消费者，改名的收益只是读起来顺）。
 *
 * 标记接口，不带方法：事件字段差异太大，公共方法只会重复 `instanceof`。
 * 实现者是 `final readonly` 值对象；Win32 `MSG` 在 `Platform::pumpEvents()` 就翻成这些对象。
 * 新增方法必须有真实消费者（A15）。
 *
 * @api
 */
interface InputEvent
{
}
