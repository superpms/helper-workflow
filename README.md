# helper-workflow

SuperPMS 工作流 Composer 包：工作流 JSON 校验、节点与工作流构建、引用路径取值与写入、公式文本校验。字段规则与请求信封模板由 `superpms/helper-fetch` 的 `ParamRules`、`EnvelopeTemplate` 提供。server 设计流程时与调度网关 `superpms/workflow` 运行时共用。

## 安装

```sh
composer require superpms/helper-workflow
```

需要 PHP 8.2、`superpms/helper-fetch`（字段规则、请求信封模板）与 `superpms/program-condition`（操作符目录）。

## 公开接口

| 接口 | 作用 |
| --- | --- |
| `WorkflowValidator::validate(array $workflow, array $namedNodes = [])` | 返回错误列表 `{node, path, message}`，空数组为通过；传入具名节点名时检查 code 模式引用 |
| `WorkflowValidator::validateNode(array $node, array $namedNodes = [])` | 单节点校验，返回格式同上；指向其他节点的引用是否存在、下游字段声明、接线归属、环、起始节点与 runtime 声明由 `validate()` 校验 |
| `WorkflowValidator::credentialNames(array $workflow)` | 工作流中全部模板 `{credentials.名称}` 引用的凭据名，运行时由 `credentials` 提供 |
| `WorkflowValidator::successors(array $node)` | 非接线节点的后继 uuid |
| `WorkflowValidator::wireTargets(array $wire)` | 接线节点下游，按指向次数从多到少 |
| `WorkflowValidator::APPROVALS_FIELD`、`APPROVALS_RULE` | 审批节点审批记录的字段名与字段规则 |
| `HookScope` | 节点内引用的声明范围与模板占位符位置检查 |
| `NodeBuilder` | 业务节点基类，`$input`、`$output` 为字段规则，实例提供 `uuid`、`inputRules`、`outputRules` |
| `WorkflowBuilder` | `runtime()`、`add()`、`starts()`、`connect()`、`wire()`、`build()` 组装并校验工作流 |
| `Reference::parse(string)->resolve(array $scope)` | 引用路径取值；`Reference::write()` 按点路径写入 |
| `Formula::references()`、`Formula::bind()` | 公式文本校验与变量绑定 |

格式与规则见 APM：superpms 框架端 → 工作流 →《工作流表达式规则》《helper-workflow 工作流校验与类型》。

## 许可

Apache-2.0，见 `LICENSE.txt`。
