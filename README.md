# helper-workflow

SuperPMS 工作流 Composer 包：工作流 JSON 校验、数据类型声明与检测、引用路径取值与写入、公式文本校验。server 设计流程时与调度网关 `superpms/workflow` 运行时共用。

## 安装

```sh
composer require superpms/helper-workflow
```

需要 PHP 8.2、`superpms/helper-fetch`（请求信封校验）与 `superpms/program-condition`（操作符目录）。

## 公开接口

| 接口 | 作用 |
| --- | --- |
| `WorkflowValidator::validate(array $workflow, array $namedNodes = [])` | 返回错误列表 `{node, path, message}`，空数组为通过；传入具名节点名时检查 code 模式引用 |
| `WorkflowValidator::validateNode(array $node, array $namedNodes = [])` | 单节点校验，返回格式同上；只校验节点自身声明及后继、接线映射的格式，指向其他节点的引用是否存在、下游字段声明、接线归属、环与起始节点由 `validate()` 校验 |
| `WorkflowValidator::runtimeFields(array $workflow)` | 工作流中全部 `runtime.xxx` 引用的字段名 |
| `WorkflowValidator::globalNames(array $workflow)` | 工作流中全部请求信封 `global` 引用的公共请求名，运行时由 `global_request` 提供 |
| `WorkflowValidator::successors(array $node)` | 非接线节点的后继 uuid |
| `WorkflowValidator::wireTargets(array $wire)` | 接线节点下游，按指向次数从多到少 |
| `Type::parse(string)->check($value)` | 解析类型声明并检查值，返回错误原因、null |
| `Schema::parse(array)` | 节点 input、output 结构声明：`check`、`pick`、`missing`、`wrap` |
| `Reference::parse(string)->resolve(array $scope)` | 引用路径取值；`Reference::write()` 按点路径写入 |
| `Formula::references()`、`Formula::bind()` | 公式文本校验与变量绑定 |

格式与规则见 APM：superpms 框架端 → 跨项目协议 →《工作流表达式规则》。

## 许可

Apache-2.0，见 `LICENSE.txt`。
