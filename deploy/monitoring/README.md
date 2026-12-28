# AI Industry 监控告警资产

本目录提供可直接接入 Prometheus / Alertmanager / Grafana 的配置模板，对应 `docs/ops/observability.md`。

## 文件

- `prometheus.yml`：抓取 `nginx:80/metrics`（`/metrics` 由 nginx 转发到 Laravel），使用 Bearer token 文件 `/etc/prometheus/secrets/ops_metrics_token`（内容为 `OPS_METRICS_TOKEN`）。
- `alert.rules.yml`：8 条告警规则（整体故障、检查项降级、队列积压、发件箱积压、备份过期、恢复演练缺失/失败/过期、磁盘不足、附件扫描器 noop）。
- `grafana-dashboard.json`：运营总览仪表盘（Up、队列/发件箱、磁盘、心跳、备份/演练年龄、检查项状态）。

## 接入步骤

1. 在应用环境设置 `OPS_METRICS_TOKEN=<随机长 token>`（`install.sh` 会在全新 `.env` 中自动生成），并在 Prometheus 主机写入同内容文件 `ops_metrics_token`（权限 0400，建议 Docker/K8s Secret 挂载）。
2. 将 `prometheus.yml` 与 `alert.rules.yml` 挂载到 Prometheus 容器/服务；按实际部署修改 `targets`（默认 `nginx:80`，与 `docker-compose.yml` 的 nginx 服务名一致；php-fpm 容器不提供 HTTP）。
3. 配置 Alertmanager 路由（示例）：
   ```yaml
   route:
     receiver: ops-oncall
     group_by: [alertname, severity]
     routes:
       - matchers: [severity="critical"]
         receiver: ops-critical
   receivers:
     - name: ops-oncall
       webhook_configs:
         - url: https://im.example.internal/hooks/ai-industry-warn
     - name: ops-critical
       webhook_configs:
         - url: https://im.example.internal/hooks/ai-industry-critical
   ```
4. 在 Grafana 导入 `grafana-dashboard.json`（数据源选择上述 Prometheus）。
5. 验证：`curl -H "Authorization: Bearer $OPS_METRICS_TOKEN" http://nginx:80/metrics` 返回 `ai_industry_up 1`；停止 scheduler 后 `ai_industry_check_status{check="scheduler"} 0` 在阈值内触发告警。

## 建议

- 抓取间隔 30s，告警 `for` 已按指标类别设置（2m/10m/15m/30m/1h）。
- 通知渠道与值班表属于部署环境配置；上线前按 `docs/ops/runbooks.md` 完成一次告警演练并记录。
- 生产若使用 HTTPS/内网 mTLS，在 `scrape_configs` 增加 `tls_config` 或 `scheme: https`。
