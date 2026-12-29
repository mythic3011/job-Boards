# Job Boards walkthroughs

The screenshots and videos below come from a local demonstration using sample accounts. Captions are available as separate WebVTT files.

## Browse jobs

![Job listings](assets/walkthroughs/jobs.png)

![Job detail and requirements](assets/walkthroughs/job-detail.png)

[Watch the browsing walkthrough](assets/walkthroughs/browse.mp4) · [English captions](assets/walkthroughs/browse.vtt)

## Administration and audit

![Admin dashboard](assets/walkthroughs/dashboard.png)

![User directory](assets/walkthroughs/directory.png)

![Denied sign-in in the audit log](assets/walkthroughs/audit.png)

## Monitoring

![Grafana view of account lock, denied sign-in and unlock](assets/walkthroughs/auth-metrics.png)

![Grafana filtered to the denied sign-in](assets/walkthroughs/denial.png)

The recording shows a local operator locking a sample account, a denied sign-in from a separate session and an unlock. A one-time export of the three PostgreSQL audit records feeds the recording dashboard in Loki. The dashboard shows the recorded events and their timestamps.

[Watch the admin walkthrough](assets/walkthroughs/admin.mp4) · [English captions](assets/walkthroughs/admin.vtt)

## Further reading

- [Architecture](architecture.md)
- [Security demo runbook](runbooks/security-demo.md)
- [Security evidence](security-evidence.md)
