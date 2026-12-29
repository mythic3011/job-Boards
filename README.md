# Job Boards

A Laravel job board with applicant, employer and administrator workflows. The local Docker stack includes a reverse proxy, security controls and an observability stack.

[![Admin dashboard showing platform counts and security signals](docs/assets/walkthroughs/dashboard.png)](docs/assets/walkthroughs/admin.mp4)

## See it in action

| Walkthrough | Video |
| --- | --- |
| Browse jobs | [Watch the video](docs/assets/walkthroughs/browse.mp4) · [Captions](docs/assets/walkthroughs/browse.vtt) |
| Admin and monitoring | [Watch the video](docs/assets/walkthroughs/admin.mp4) · [Captions](docs/assets/walkthroughs/admin.vtt) |

[![Job listings with search and sorting](docs/assets/walkthroughs/jobs.png)](docs/assets/walkthroughs/browse.mp4)

The admin walkthrough follows a sample account lock, a denied sign-in and an unlock through the audit log and Grafana. The dashboard uses a one-time export of local audit events to Loki. [More screenshots and context](docs/SHOWCASE.md).

## Run locally

With Docker and Docker Compose installed, start the combined local stack.

```bash
docker compose up -d --build
```

Open [the application](https://localhost/). Monitoring uses a separate login at [the monitoring gateway](https://localhost/monitoring/login). The [deployment guide](docs/deployment.md#local-deployment) explains the local startup path. The PHP application targets PHP 8.5.

## Find a guide

| I want to… | Guide |
| --- | --- |
| Understand the services | [Architecture](docs/architecture.md) |
| Review security controls and evidence | [Security evidence](docs/security-evidence.md) |
| Review audit and monitoring flows | [Security demo runbook](docs/runbooks/security-demo.md) |
| Deploy or select a profile | [Deployment](docs/deployment.md) and [profile guide](docs/runbooks/deploy-profile-guide.md) |
| Choose a verification path | [Verification runbook](docs/runbooks/test-verification-paths.md) |
| Prepare the isolated blue team VM | [Operator preconditions](docs/runbooks/operator-preconditions-blue-team-vm.md) and [runtime map](docs/runbooks/blue-team-vm-runtime-map.md) |

## Project notes

Laravel, PHP, PostgreSQL, Redis, Docker Compose, Nginx, CrowdSec, Prometheus, Grafana, Loki and Promtail support the application and its local operations. See the [portfolio summary](docs/portfolio-summary.md) and [lessons learned](docs/lessons-learned.md) for context.

Local checks and clean VM proof have different requirements. The verification runbook explains which evidence each path produces. Keep generated monitoring credentials out of commits.
