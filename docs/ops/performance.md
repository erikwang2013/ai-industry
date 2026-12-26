# 性能压测与容量基线（P6-PERF-01）

## 工具与脚本

- API 压测脚本：`scripts/perf/k6-smoke.js`（k6）。覆盖 `/healthz`、登录、`/api/v1/me`、元数据、看板、实体列表。
- 运行示例：
  ```bash
  BASE_URL=http://127.0.0.1:8000 TENANT_CODE=demo USERNAME=admin PASSWORD='***' \
    k6 run scripts/perf/k6-smoke.js
  ```
- 阈值：`http_req_failed < 1%`、`p(95) < 1000ms`、`checks > 99%`；按环境调整并记录基线。

## 压测场景（建议逐项执行）

1. **读多写少**：实体列表/详情/看板查询并发 50-100 VU，持续 10-30 分钟；观察 p95、数据库慢查询、SafeCache 命中率。
2. **导入/导出**：CSV 预览/提交（5MB / 5000 行）、归档导出、实体导出；验证内存、事务与队列任务耗时。
3. **表单/审批写入**：带 `Idempotency-Key` 的并发提交与审批动作；验证乐观锁 409、幂等重放与 B12 审计写入吞吐。
4. **通知/队列**：批量通知入队 + `SendNotificationJob` 消费；观察 `queue_pending`、`failed_jobs_24h`、发件箱积压与锁竞争。
5. **Agent/LLM**：并发 Agent 运行（mock Provider）、Token 成本与超时；观察外部调用不占用数据库事务。
6. **租户隔离/大租户**：单租户大表与大 schema、多租户混跑；验证查询计划索引、租户数据范围与 noisy-neighbor 控制。
7. **运维动作**：`maintenance:partitions --ensure`、`storage-report`、备份/恢复演练在业务低峰验证锁与 I/O 影响。

## 记录与门禁

- 每次压测记录：版本、环境规格、数据集规模、并发曲线、p50/p95/p99、错误率、DB CPU/连接数、队列深度、慢查询 Top N。
- 容量基线写入发布记录；任何回归超过 20% 需定位原因。
- 当前测试为单机 4C8G 起步的推荐基线；引入 Redis/读写分离/HA 前必须以实测数据为依据。
