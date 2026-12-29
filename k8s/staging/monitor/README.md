# One-node K3s staging

Use the local installer in README.md first, with this version of the files. If the previous ZIP was installed, review and merge the updated config/vps.php, VpsController.php and VpsTest.php before rerunning. Keep your existing gateway and frontend deployment. Build the updated Laravel and Next.js images through your existing workflow. Nothing here applies itself.

## Integrate with the existing Kustomize staging folder

1. Copy this package's k8s folder to codebridge-services/k8s/staging/vps-monitor.
2. In vps-monitor/auth-patch.yaml set VPS_ADMIN_IDS to the quoted, comma-separated IDs of trusted Super Admin accounts. Blank denies all. Keep VPS_DEMO false. Authorization also requires the existing platform telemetry permission.
3. Append the following to the existing resources list in k8s/staging/kustomization.yaml and add the top-level patches key (append to it if it exists).

```yaml
  - vps-monitor
patches:
  - path: vps-monitor/auth-patch.yaml
```

The auth patch belongs in the parent, where auth-service is defined. Do not apply the patch as a standalone Deployment. The private Service name assumes the same codebridge-staging namespace. The patch supplies the Kubernetes node name through the Downward API. This assumes exactly one node.

## Review before deployment

From codebridge-services against your staging context, with the normal staging secrets rendered, run:

    kubectl config current-context
    kubectl apply --dry-run=server -k k8s/staging

Use sudo k3s kubectl in place of kubectl on the VPS. Confirm NetworkPolicy enforcement is enabled. The exporter needs a read-only host root mount for host disk and system readings. This exposes host-readable files to that container and requires hostPath permission. Do not weaken admission policies if it is rejected. Use a platform-managed exporter instead. No service account token, host networking, host ports, external Ingress or cluster roles are added. Review pinned images with your normal image scanning process.

## Deployment and verification

Deploy through your existing staging pipeline only after review. Confirm the auth image includes the updated Laravel files and that Laravel config is cached after environment injection.

    kubectl -n codebridge-staging rollout status deployment/cb-monitor
    kubectl -n codebridge-staging rollout status deployment/auth-service
    kubectl -n codebridge-staging logs deployment/cb-monitor -c node-exporter --tail=30
    kubectl -n codebridge-staging port-forward service/cb-monitor 19090:9090

From another terminal on the same machine:

    curl -fsSG http://127.0.0.1:19090/api/v1/query --data-urlencode 'query=up{job="node"}'

Expect 1. Allow two minutes for CPU rates. Check /super-admin/infrastructure and compare with kubectl get nodes, free -h and df -h /. Check that unauthorized accounts are denied. Network readings are deliberately N/A because the pod network would misrepresent host traffic. Temperature requires a matching host CPU sensor. Prometheus stores up to six hours of temporary history in emptyDir, lost on pod replacement. The panel shows recent browser samples only. Pod-level data is separate, available via kubectl top pods -A when Metrics Server is healthy.

To roll back remove the resource and patch entries, restore the prior application builds via the pipeline, and remove only the cb-monitor Deployment, Service, NetworkPolicy and its generated cb-prometheus ConfigMap if left behind. Do not delete the staging namespace.
