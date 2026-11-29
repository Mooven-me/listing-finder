# Deploying Listing Finder on Kubernetes (k3s + Traefik)

This folder contains the Kubernetes manifests to deploy **Listing Finder** (FrankenPHP web dashboard, Symfony Messenger/Scheduler worker, and an internal **SearXNG** instance for domain-agnostic product datasheet lookups) on a k3s cluster using the built-in Traefik ingress controller and your shared in-cluster PostgreSQL service (`postgres-postgresql.postgres.svc.cluster.local`).

## 1. Container Image (`ghcr.io/mooven-me/listing-finder:latest`)

Both `deployment-web.yaml` and `deployment-worker.yaml` pull the pre-built `linux/amd64` production image directly from GitHub Container Registry (`ghcr.io/mooven-me/listing-finder:latest` with `imagePullPolicy: Always`), published automatically whenever a Git release tag is pushed.

> **First-time GHCR note:** Make sure the `listing-finder` package visibility on GitHub is set to **Public** (one-time setting after the first tagged release push) so `k3s` can pull without `imagePullSecrets`.

*(Optional local/air-gapped fallback: to test an untagged local build directly on a k3s node, run `docker build --target frankenphp_prod -t ghcr.io/mooven-me/listing-finder:latest .` and `docker save ghcr.io/mooven-me/listing-finder:latest | sudo k3s ctr images import -`, and temporarily set `imagePullPolicy: IfNotPresent`.)*

## 2. Create the Secret (`listing-finder-secret`)

Copy `k8s/secret.example.yaml` to `k8s/secret.local.yaml` (git-ignored), fill in your real `APP_SECRET`, `DATABASE_URL`, and Mercure JWT secret, and apply it:

```bash
kubectl apply -f k8s/namespace.yaml
cp k8s/secret.example.yaml k8s/secret.local.yaml
# Edit k8s/secret.local.yaml with your real values
kubectl apply -f k8s/secret.local.yaml
```

## 3. Deploy the Application

```bash
kubectl apply -k k8s/
kubectl -n listing-finder rollout restart deployment/listing-finder-web deployment/listing-finder-worker
kubectl -n listing-finder rollout status deployment/listing-finder-web
kubectl -n listing-finder rollout status deployment/listing-finder-worker
kubectl -n listing-finder rollout status deployment/searxng
```

## 4. Access the Dashboard

- Via DNS (if configured in your local DNS): `https://listing-finder.home.arpa` or `http://listing-finder.home.arpa`
- Via your k3s node IP directly (through Traefik): `https://<node-ip>/` or `http://<node-ip>/`

## 5. Run Console Commands in k8s

```bash
kubectl -n listing-finder exec -it deploy/listing-finder-web -- php bin/console app:search:results
kubectl -n listing-finder exec -it deploy/listing-finder-web -- php bin/console app:search:start --price=50 "canon printer ax380"
```

## 6. Stop Docker Compose Production Containers (to avoid port conflicts)

If you previously ran the app with Docker Compose on ports 80/443, stop it before relying on k3s Traefik:

```bash
docker compose -f compose.yaml -f compose.prod.yaml down
```
