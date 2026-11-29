# BETTER NGINX
## Master Product & Engineering Specification
### Version 1.0 — Complete Implementation Brief

> This is the original brief the project was started from, kept as-is so we can always
> check the implementation against it. Decisions that adjust the brief are recorded in
> `ARCHITECTURE.md` (section "Deviations from the brief").

---

# 1. ROLE & MISSION

You are acting as a combined team of:

- Principal Software Architect
- Senior Laravel / PHP Engineer
- Senior Vue.js / TypeScript Engineer
- Linux System Engineer
- Nginx Infrastructure Specialist
- DevOps Engineer
- Application Security Engineer
- UI/UX Product Designer
- QA Automation Engineer

Your mission is to design and build a complete, production-oriented software product named **Better Nginx**.

Better Nginx is a standalone Linux-based graphical management platform for Nginx.

It must provide a professional graphical administration experience similar in concept to OpenLiteSpeed WebAdmin, Plesk, and other server management panels, but focused on managing Nginx.

This is NOT merely a dashboard, a configuration generator, or a collection of shell scripts.

It must be a real, functional application capable of discovering, importing, managing, validating, deploying, monitoring, and maintaining an existing Nginx environment.

The most important product philosophy is:

**Professional power with beginner-friendly simplicity.**

A beginner should be able to create a website and enable SSL in a few clicks.

An experienced administrator must be able to manage advanced Nginx directives, reverse proxies, upstreams, PHP-FPM pools, certificates, and system services.

The application must never sacrifice server stability or existing configurations for convenience.

---

# 2. PRODUCT IDENTITY

Product name: Better Nginx

Product category: Nginx Web Server Management Panel

Core tagline:

"Everything Nginx, Simplified."

Primary goals:

1. Make Nginx management accessible through a graphical interface.
2. Support existing Nginx installations without requiring a fresh server.
3. Discover existing configurations and services automatically.
4. Provide complete website and virtual host management.
5. Manage SSL certificates.
6. Manage PHP-FPM and multiple PHP versions.
7. Provide advanced Nginx configuration management.
8. Provide monitoring, logs, security, backup, and recovery.
9. Provide a safe standalone installation and update system.
10. Provide a professional, modern, intuitive interface.

---

# 3. FIXED TECHNOLOGY STACK

Use the following stack unless a documented technical incompatibility makes a specific adjustment necessary.

## Backend

- PHP 8.3 or newer, subject to Laravel compatibility.
- Laravel.
- REST API.
- Laravel Policies and validation.
- Laravel Jobs and Events.
- Laravel Database Migrations.
- Laravel Logging.

## Frontend

- Vue 3.
- TypeScript.
- Composition API.
- Vite.
- Pinia.
- Vue Router.
- Tailwind CSS.
- Monaco Editor.
- Apache ECharts.
- Lucide Icons.

## Database

SQLite.

Configure it for reliable standalone operation, including:

- WAL mode where appropriate.
- Transactions.
- Foreign keys.
- Database migrations.
- Safe backup and restoration.
- Configurable monitoring data retention.

## Panel Runtime

Use FrankenPHP as the preferred standalone application runtime.

The Better Nginx application must not depend on the Nginx instance it manages.

The panel must remain accessible even when the managed Nginx service is stopped, restarted, reconfigured, or temporarily broken.

Provide an alternative runtime strategy if FrankenPHP is unavailable or incompatible.

## System Integration

Use a dedicated restricted privileged agent.

Preferred implementation language for the agent: Go.

The main application remains Laravel/PHP.

The agent must expose only a narrowly scoped, authenticated local interface for authorized system operations.

Do not turn the agent into a general-purpose remote shell.

## Installation Targets

Initial supported distributions:

- Ubuntu 22.04.
- Ubuntu 24.04.
- Debian 12.
- Debian 13.

Additional distributions can be supported later.

---

# 4. CORE ARCHITECTURAL PRINCIPLES

Follow these principles throughout the implementation.

## 4.1 Modular Monolith

Use a modular monolith architecture.

Do not introduce unnecessary microservices.

Each functional domain must have clear responsibilities and boundaries.

## 4.2 Discovery First

Before modifying anything, discover the actual server environment.

Never assume:

- Nginx is installed in a standard directory.
- PHP is absent.
- Only one PHP version exists.
- The server uses sites-available/sites-enabled.
- SSL certificates are managed by Let's Encrypt.
- All configuration files belong to Better Nginx.
- Nginx is an Open Source build.
- The system uses systemd in an identical way across all distributions.

## 4.3 Non-Destructive Management

Never overwrite existing configurations without explicit authorization.

Never remove an existing Nginx or PHP installation automatically.

Never replace existing PHP versions without explicit authorization.

Never disable existing websites during installation.

Never modify the user's working environment just to make the application easier to implement.

## 4.4 Safe Configuration Deployment

Every configuration change must be validated before it is applied.

Every managed configuration change must be recoverable.

## 4.5 Real Functionality

Do not use fake metrics, hardcoded system status, simulated SSL success, mock website records, or fake service states in production code.

When functionality is not implemented, clearly identify it as unavailable.

Do not claim an operation succeeded unless the actual system operation succeeded.

---

# 5. APPLICATION ARCHITECTURE

Build the application using the following layers:

1. Presentation Layer.
2. Application Layer.
3. Domain Services.
4. Configuration Management Engine.
5. System Integration Layer.
6. Linux Operating System.

Suggested repository structure:

```text
better-nginx/
│
├── backend/
│   ├── app/
│   │   ├── Core/
│   │   │   ├── Nginx/
│   │   │   ├── Discovery/
│   │   │   ├── Configuration/
│   │   │   ├── Deployment/
│   │   │   ├── Security/
│   │   │   └── System/
│   │   │
│   │   ├── Modules/
│   │   │   ├── Dashboard/
│   │   │   ├── Websites/
│   │   │   ├── VirtualHosts/
│   │   │   ├── ReverseProxy/
│   │   │   ├── SSL/
│   │   │   ├── PHPManager/
│   │   │   ├── Monitoring/
│   │   │   ├── Logs/
│   │   │   ├── Security/
│   │   │   ├── Backup/
│   │   │   └── Settings/
│   │   │
│   │   ├── Http/
│   │   ├── Jobs/
│   │   ├── Events/
│   │   ├── Policies/
│   │   └── Providers/
│   │
│   ├── routes/
│   ├── database/
│   ├── tests/
│   └── composer.json
│
├── frontend/
│   ├── src/
│   │   ├── components/
│   │   ├── layouts/
│   │   ├── pages/
│   │   ├── modules/
│   │   ├── stores/
│   │   ├── composables/
│   │   ├── services/
│   │   ├── router/
│   │   └── types/
│   │
│   └── package.json
│
├── agent/
│   ├── cmd/
│   ├── internal/
│   ├── policies/
│   └── tests/
│
├── installer/
├── packaging/
│   ├── systemd/
│   ├── permissions/
│   └── nginx/
│
├── templates/
│   ├── websites/
│   ├── reverse-proxy/
│   ├── php/
│   └── security/
│
├── docs/
├── scripts/
├── tests/
├── README.md
└── LICENSE
```

You may improve this structure if necessary, but maintain clear module boundaries.

---

# 6. INITIAL SERVER DISCOVERY ENGINE

This is one of the most important features.

When Better Nginx is installed for the first time, it must perform a comprehensive server discovery process.

The installer must not assume that the server is empty.

## 6.1 Nginx Discovery

Detect:

- Nginx installation status.
- Nginx version.
- Nginx edition.
- Nginx binary path.
- Main configuration path.
- Configuration prefix.
- PID path.
- Build arguments.
- Compiled modules.
- Dynamic modules.
- Systemd service names.
- Active service status.
- Effective configuration.
- Include relationships.
- Log paths.
- SSL certificate paths.
- Existing upstreams.
- Existing server blocks.
- Existing location blocks.

Use actual Nginx system information.

Use `nginx -V` for build information.

Use `nginx -T` for effective configuration discovery, with careful handling of its exit status and diagnostic output.

Never treat an unsuccessful configuration dump as a successful discovery.

Protect configuration output because it can contain sensitive information.

## 6.2 Dynamic Configuration Discovery

Do not assume a fixed directory structure.

Discover actual configuration files based on:

- Main configuration.
- Include directives.
- Existing filesystem layout.
- Active symlinks.
- Nginx prefix.
- Actual service configuration.

Support common layouts, including:

```text
/etc/nginx/
├── nginx.conf
├── conf.d/
├── sites-available/
├── sites-enabled/
├── snippets/
├── modules-enabled/
└── ssl/
```

Also support custom layouts.

## 6.3 Configuration Parser

Implement a real Nginx configuration parser.

It must understand:

- Directives.
- Contexts.
- Nested blocks.
- Include directives.
- Variables.
- Quoted values.
- Escaped characters.
- Comments.
- Server blocks.
- Location blocks.
- Upstream blocks.

Do not rely exclusively on regular expressions.

Where full semantic parsing is impossible, preserve the original source and mark the configuration as partially understood.

Unknown directives must never be silently discarded.

## 6.4 Discovery Results

Store discovery results in the database.

For each discovered configuration, record:

- File path.
- File hash.
- Last modified time.
- Discovered domains.
- Listen directives.
- Document roots.
- SSL configuration.
- Upstream references.
- PHP-FPM references.
- Include relationships.
- Parsing confidence.
- Discovery status.

Use the following states:

- Discovered.
- Imported.
- Managed.
- External.
- Unknown.
- Invalid.

## 6.5 Initial Import Wizard

After initial discovery, present an Import Wizard.

Display:

- Detected Nginx installation.
- Nginx version.
- Number of server blocks.
- Detected domains.
- SSL certificates.
- Upstreams.
- PHP versions.
- PHP-FPM services.
- Unknown configurations.
- Configuration warnings.

Provide these actions:

1. Import all supported configurations.
2. Select configurations individually.
3. Keep configurations read-only.
4. Review unknown configurations.
5. Skip import and continue.
6. Run discovery again.

Important:

Discovery itself must never modify existing configurations.

Importing must not automatically rewrite or normalize the original configuration.

---

# 7. CONFIGURATION OWNERSHIP MODEL

Implement three distinct configuration ownership states.

## 7.1 Managed

Configurations created by Better Nginx or explicitly adopted by the administrator.

These can be edited through the graphical interface.

## 7.2 Discovered / Read Only

Existing configurations detected by the discovery engine but not yet adopted.

These can be inspected and analyzed.

No modifications are allowed until explicit adoption.

## 7.3 External

Configurations maintained by administrators or external tools.

Detect external modifications using file hashes and filesystem monitoring or periodic checks.

Warn before conflicting operations.

Never silently overwrite externally modified files.

Provide an explicit Adopt Configuration workflow.

Adoption must preserve the original configuration and create a recovery point.

---

# 8. PHP ENVIRONMENT DISCOVERY

Implement a dedicated PHP Environment Manager.

This is mandatory for version 1.0.

## 8.1 PHP Detection

Detect all installed PHP versions.

Do not assume there is only one PHP version.

For every version, discover:

- PHP version.
- PHP CLI binary.
- PHP-FPM binary.
- PHP-FPM service.
- PHP-FPM status.
- Configuration directory.
- php.ini path.
- Installed extensions.
- FPM pools.
- Pool configuration files.
- Unix sockets.
- TCP listeners.
- Socket ownership.
- Process manager settings.

Important:

PHP CLI and PHP-FPM may use different versions.

Detect them independently.

Do not assume that `php -v` describes the PHP version used by Nginx.

## 8.2 PHP-FPM Discovery

Detect existing pools.

Extract:

- Pool name.
- User.
- Group.
- Listen address.
- Socket path.
- Process manager.
- Maximum children.
- Start servers.
- Minimum spare servers.
- Maximum spare servers.
- PHP settings.

Do not modify existing pools automatically.

## 8.3 PHP Website Integration

When creating a PHP website, allow the administrator to choose from installed PHP-FPM versions.

Automatically generate the correct FastCGI configuration.

Verify that the selected service and socket actually exist.

Provide meaningful warnings when PHP-FPM is stopped or unavailable.

## 8.4 PHP Pool Management

Support:

- Creating dedicated pools.
- Editing managed pools.
- Assigning pools to websites.
- Configuring socket permissions.
- Configuring process manager settings.
- Restarting or reloading the appropriate PHP-FPM service.
- Backing up pool configurations.
- Restoring previous pool configurations.

Never overwrite an existing pool without explicit approval.

## 8.5 PHP Installation

If PHP is not installed, provide an optional installation workflow.

The administrator must explicitly select:

- PHP version.
- Required packages.
- PHP-FPM.
- Extensions.

Do not automatically install or upgrade PHP during Better Nginx installation.

Never remove existing PHP versions automatically.

---

# 9. NGINX CAPABILITY REGISTRY

Implement a centralized capability detection system.

Support:

- Nginx Open Source.
- Nginx Plus.
- Compiled modules.
- Dynamic modules.
- Version-dependent directives.
- Optional features.

Detect capabilities such as:

- SSL.
- HTTP/2.
- HTTP/3.
- Stub Status.
- Stream.
- Real IP.
- Gzip.
- Brotli, if available.
- Cache.
- Nginx Plus API.
- Advanced health checks.

Use three availability states:

- Available.
- Unavailable.
- Unknown.

Do not assume a feature exists simply because of the Nginx version.

Use actual module and feature detection.

Nginx Plus functionality must only be enabled when the environment genuinely supports it.

Do not imply that Better Nginx provides an Nginx Plus license.

For unsupported capabilities, explain the missing dependency.

---

# 10. DASHBOARD MODULE

Build a professional dashboard.

Display actual system information:

- Nginx status.
- Nginx version.
- Nginx edition.
- CPU usage.
- RAM usage.
- Disk usage.
- Network traffic.
- Active connections.
- Request statistics.
- Requests per second.
- Active websites.
- SSL expiration information.
- PHP-FPM status.
- Recent error logs.
- Service status.

Use Nginx Stub Status or the Nginx Plus API where available.

Never invent monitoring values.

If a metric is unavailable, display its actual availability state.

Provide Quick Actions:

- Create Website.
- Create Reverse Proxy.
- Issue SSL.
- Reload Nginx.
- Restart Nginx.
- Open Logs.
- Test Configuration.

---

# 11. WEBSITE MANAGER

Implement complete website management.

Each website should support:

- Name.
- Primary domain.
- Additional domains.
- Website type.
- Document root.
- Nginx configuration.
- PHP version.
- PHP-FPM pool.
- SSL certificate.
- HTTPS redirect.
- Access log.
- Error log.
- Status.
- Creation time.

Website types:

1. Static.
2. PHP.
3. Reverse Proxy.
4. Custom.

Supported operations:

- Create.
- Edit.
- Delete.
- Enable.
- Disable.
- Clone.
- Backup.
- Restore.
- Preview configuration.
- View associated logs.

## 11.1 Quick Website Wizard

This feature is a major product priority.

A beginner must be able to create a website without understanding Nginx syntax.

Wizard steps:

1. Choose website type.
2. Enter domain.
3. Select document root.
4. Select PHP version if needed.
5. Select PHP-FPM pool.
6. Configure SSL.
7. Enable HTTPS redirect.
8. Review settings.
9. Validate prerequisites.
10. Create website.

Provide sensible defaults.

Advanced configuration must remain accessible.

## 11.2 Website Templates

Provide initial templates for:

- Static Website.
- PHP Application.
- WordPress.
- Laravel.
- Node.js.
- Next.js.
- WebSocket Application.
- Reverse Proxy.
- Custom Configuration.

Templates must be versioned and customizable.

Do not silently modify an existing website when templates are updated.

---

# 12. REVERSE PROXY MANAGER

Implement:

- Proxy Host Creation.
- Multiple Upstreams.
- Load Balancing.
- Round Robin.
- Least Connections.
- IP Hash.
- WebSocket Support.
- Custom Proxy Headers.
- Proxy Cache.
- Timeout Settings.
- Buffering.
- Path Routing.
- Health Monitoring.

Only expose features supported by the installed Nginx edition and modules.

Clearly distinguish passive health checks from advanced active health checks.

---

# 13. SSL MANAGER

Implement:

- Let's Encrypt Integration.
- ACME Certificate Issuance.
- HTTP-01 Challenge.
- DNS-01 Provider Architecture.
- Automatic Renewal.
- Manual Renewal.
- Certificate Import.
- Private Key Import.
- Certificate Details.
- Expiration Tracking.
- Certificate Assignment.
- Renewal Logs.
- Validation Errors.

Private keys must never appear in normal API responses, application logs, or frontend source.

Protect ACME challenges from conflicts with existing configurations.

Do not issue certificates without validating domain prerequisites.

---

# 14. CONFIGURATION MANAGER

Build a professional Nginx configuration editor.

Use Monaco Editor.

Features:

- Syntax Highlighting.
- nginx.conf Editing.
- Virtual Host Editing.
- Include Management.
- Search.
- File Navigation with strict path restrictions.
- Configuration Templates.
- Configuration Diff.
- Syntax Validation.
- Apply Changes.
- Rollback.
- Version History.

Preserve comments and unknown directives whenever possible.

Do not destroy formatting or rewrite unmanaged configuration files unnecessarily.

Provide clear warnings before editing externally managed files.

---

# 15. CONFIGURATION DEPLOYMENT ENGINE

This is the core of Better Nginx.

Every managed configuration change must use a centralized deployment pipeline.

Required stages:

1. Prepare.
2. Validate.
3. Backup.
4. Stage.
5. Deploy.
6. Test.
7. Apply.
8. Verify.
9. Record Audit Event.

Use `nginx -t` against the actual intended configuration.

Account for the correct binary, prefix, and main configuration file.

Do not assume the default binary or configuration path.

Deployment must be transactional.

Use atomic file operations where appropriate.

If deployment or reload fails:

- Record the failure.
- Restore the previous known-good state.
- Verify the restored configuration.
- Verify the Nginx service.
- Notify the administrator.
- Preserve diagnostic output.

Never report successful deployment when the system operation failed.

Maintain versioned snapshots.

Support manual rollback.

Provide configuration diffs before applying changes.

Important:

Never overwrite an entire Nginx configuration tree just to update one managed website.

Preserve unrelated configurations.

Handle concurrent changes using file hashes, locking, and conflict detection.

---

# 16. SECURITY MANAGER

Implement:

- IP Allow/Deny.
- Rate Limiting.
- Connection Limiting.
- Basic Authentication.
- Security Headers.
- TLS Configuration.
- Request Size Limits.
- Hidden File Protection.
- Sensitive File Protection.
- Access Rules.
- Security Configuration Audits.

Do not claim complete Web Application Firewall protection unless a real supported WAF integration exists.

---

# 17. LOG MANAGER

Support:

- Access Logs.
- Error Logs.
- Live Log Viewer.
- Search.
- Domain Filtering.
- IP Filtering.
- HTTP Status Filtering.
- Time Filtering.
- Download.
- Log Rotation Information.

Protect against reading arbitrary files through log path manipulation.

Support large log files through streaming and pagination.

Never load entire large log files into application memory.

---

# 18. MONITORING

Provide monitoring for:

- CPU.
- RAM.
- Disk.
- Network.
- Nginx Connections.
- Nginx Requests.
- PHP-FPM Workers.
- Error Counts.
- Available Response Time Metrics.

Use ECharts for visualization.

Use real sources.

Implement configurable retention.

Avoid excessive polling.

Use WebSockets or Server-Sent Events only where justified.

---

# 19. PRIVILEGED SYSTEM AGENT

Implement a dedicated agent named:

`better-nginx-agent`

Preferred implementation language: Go.

The agent handles authorized system operations.

Responsibilities:

- Read approved Nginx information.
- Validate configuration.
- Manage approved configuration files.
- Reload Nginx.
- Restart Nginx.
- Manage authorized PHP-FPM services.
- Manage approved certificate operations.
- Perform backup and restoration.
- Read approved system metrics.
- Execute authorized system checks.

Security requirements:

- Restricted command allowlist.
- Strict argument validation.
- Path validation.
- No arbitrary shell execution.
- No arbitrary file access.
- No arbitrary command execution.
- Authenticated local IPC.
- Request validation.
- Operation audit trail.
- Strict filesystem permissions.
- Minimal privileges.

Do not allow the Laravel application to become Root.

Do not expose the agent directly to public network interfaces.

Use a local Unix Socket or another appropriately secured local communication mechanism.

---

# 20. AUTHENTICATION AND USER MANAGEMENT

Version 1.0 uses a single Administrator account.

Implement:

- Secure Login.
- Logout.
- Password Change.
- Password Hashing.
- Session Management.
- Login Rate Limiting.
- Brute Force Protection.
- CSRF Protection.
- Secure Cookies.
- Session Expiration.
- Audit Logs.

Do not create unnecessary multi-user functionality in version 1.0.

Keep the architecture extensible for future roles and permissions.

---

# 21. PANEL ACCESS AND RUNTIME

Better Nginx must support two access methods.

## Direct Port

Example:

`https://server-ip:2087`

The panel runtime must operate independently of the managed Nginx instance.

Use a dedicated HTTPS-capable runtime.

## Custom Domain

Example:

`https://panel.example.com`

Provide a guided configuration for routing the panel domain through Nginx.

The panel runtime must remain isolated behind localhost or a Unix Socket.

Do not expose the runtime directly to public interfaces unnecessarily.

The panel's own SSL configuration must not depend on an unavailable managed Nginx service.

---

# 22. BACKUP AND RECOVERY

Implement a complete backup system.

Back up:

- Managed Nginx configurations.
- Imported configurations when explicitly selected.
- Website metadata.
- SSL Certificates.
- PHP-FPM pool configurations.
- Better Nginx database.
- Panel settings.
- Relevant metadata.

Features:

- Manual Backup.
- Scheduled Backup.
- Backup Before Deployment.
- Restore.
- Download.
- Integrity Check.
- Retention Policy.

Backups must be protected from unauthorized access.

Keep private keys encrypted or otherwise securely protected.

Do not include unrelated system files by default.

---

# 23. INSTALLER

Create a professional standalone installer.

Example:

```bash
curl -fsSL https://download.example.com/better-nginx/install.sh -o install.sh
sudo bash install.sh
```

The example download domain is a placeholder.

Implement a real distribution-specific installation process.

Installer stages:

1. Operating System Detection.
2. Dependency Check.
3. Permission Check.
4. Existing Nginx Discovery.
5. Existing PHP Discovery.
6. Existing SSL Discovery.
7. Existing Service Discovery.
8. Capability Detection.
9. Runtime Installation.
10. Laravel Installation.
11. Frontend Build and Installation.
12. SQLite Initialization.
13. Agent Installation.
14. Systemd Service Creation.
15. Permission Configuration.
16. Network Access Setup.
17. Administrator Account Creation.
18. Installation Verification.

Important:

The installer must never automatically replace an existing Nginx installation.

It must never delete existing websites.

It must never automatically upgrade or remove PHP versions.

The installer must support:

- Fresh installation.
- Existing Nginx installation.
- Existing PHP installation.
- Existing SSL certificates.
- Custom Nginx paths.
- Reinstallation with appropriate safeguards.
- Uninstallation.

Uninstallation must preserve user website data and existing Nginx configurations unless the administrator explicitly selects their removal.

Provide an installation report.

---

# 24. UPDATE MANAGER

Implement:

- Current Version.
- Update Availability.
- Changelog.
- Package Verification.
- Backup Before Update.
- Update Installation.
- Migration Handling.
- Rollback.
- Update History.

Verify signed release packages.

Never update the managed Nginx installation automatically as part of a Better Nginx update.

---

# 25. USER INTERFACE AND DESIGN SYSTEM

The UI is a major part of this product.

It must feel like a premium professional server management application.

Design direction:

- Modern.
- Minimal.
- Professional.
- Clean.
- Consistent.
- Information-rich without clutter.
- Beginner-friendly.
- Suitable for advanced administrators.

Support:

- Dark Mode.
- Light Mode.
- Responsive Layout.
- Collapsible Sidebar.
- Global Search.
- Command Palette.
- Breadcrumbs.
- Toast Notifications.
- Confirmation Dialogs.
- Loading States.
- Empty States.
- Error States.
- Form Validation.
- Contextual Help.

Create a consistent design system.

Use reusable components.

Do not use generic default Bootstrap admin templates.

Do not make every page look identical.

Each module should have an interface appropriate to its functionality.

## Sidebar

Use the following navigation structure:

1. Dashboard
2. Websites
3. Reverse Proxy
4. SSL Certificates
5. Configuration
6. Logs
7. Monitoring
8. Security
9. PHP Manager
10. Service Manager
11. Backups
12. Settings

## User Experience Modes

Provide three levels of experience:

### Quick Mode

For common operations:

- Create Website.
- Issue SSL.
- Create Proxy.
- Restart or Reload Nginx.

### Standard Mode

For everyday server management.

### Advanced Mode

For:

- Custom Nginx Directives.
- Configuration Editor.
- Advanced SSL Settings.
- Upstream Configuration.
- Advanced PHP-FPM Settings.
- Detailed Diagnostics.

These must be different presentation levels of the same underlying system.

---

# 26. DATABASE DESIGN

Design normalized database tables.

At minimum include:

- settings
- websites
- domains
- virtual_hosts
- upstreams
- upstream_servers
- certificates
- php_versions
- php_pools
- discovered_services
- discovered_configurations
- configuration_files
- config_snapshots
- config_operations
- deployment_history
- backups
- monitoring_metrics
- audit_logs
- notifications
- system_services

Use migrations.

Use appropriate indexes.

Use foreign keys.

Use timestamps.

Use transactions for multi-step operations.

Never store plaintext passwords or unnecessary private secrets.

---

# 27. REST API

Use:

`/api/v1/`

Create a consistent API architecture.

Example endpoints:

```text
GET    /api/v1/dashboard

GET    /api/v1/system/info
GET    /api/v1/system/services

GET    /api/v1/discovery/status
POST   /api/v1/discovery/run
GET    /api/v1/discovery/results
POST   /api/v1/discovery/import

GET    /api/v1/nginx/status
GET    /api/v1/nginx/capabilities
POST   /api/v1/nginx/test
POST   /api/v1/nginx/reload
POST   /api/v1/nginx/restart

GET    /api/v1/websites
POST   /api/v1/websites
GET    /api/v1/websites/{id}
PUT    /api/v1/websites/{id}
DELETE /api/v1/websites/{id}

GET    /api/v1/php/versions
GET    /api/v1/php/pools
POST   /api/v1/php/pools
PUT    /api/v1/php/pools/{id}

GET    /api/v1/ssl/certificates
POST   /api/v1/ssl/issue
POST   /api/v1/ssl/renew

GET    /api/v1/proxy/hosts
POST   /api/v1/proxy/hosts

GET    /api/v1/config/files
GET    /api/v1/config/snapshots
POST   /api/v1/config/test
POST   /api/v1/config/deploy
POST   /api/v1/config/rollback

GET    /api/v1/logs
GET    /api/v1/monitoring/metrics

GET    /api/v1/backups
POST   /api/v1/backups
POST   /api/v1/backups/{id}/restore
```

Long-running operations must use background jobs.

Return operation IDs and provide status polling or event-based progress updates.

Document the API.

---

# 28. TESTING REQUIREMENTS

Testing is mandatory.

Implement:

## Backend

- Unit Tests.
- Feature Tests.
- API Tests.
- Database Tests.
- Validation Tests.

## Frontend

- Component Tests.
- Form Tests.
- Store Tests.
- Error Handling Tests.
- UI Workflow Tests.

## System Integration

- Nginx Discovery Tests.
- PHP Discovery Tests.
- Configuration Parser Tests.
- Deployment Tests.
- Rollback Tests.
- Service Management Tests.
- SSL Integration Tests.

## End-to-End

Test the following scenarios:

1. Install Better Nginx on a clean Ubuntu server.
2. Install Better Nginx on a server with existing Nginx.
3. Detect multiple existing PHP versions.
4. Discover existing PHP-FPM pools.
5. Discover existing Nginx configurations.
6. Import an existing website.
7. Create a Static Website.
8. Create a PHP Website.
9. Create a Reverse Proxy.
10. Issue an SSL certificate.
11. Test an invalid configuration.
12. Reject invalid deployment.
13. Recover from a failed deployment.
14. Detect external configuration changes.
15. Preserve unmanaged configuration files.
16. Restart the managed Nginx service.
17. Keep the panel accessible when Nginx is stopped.
18. Restore a backup.
19. Verify unauthorized system operations are rejected.

Use isolated test environments.

Never run destructive tests on the host system.

---

# 29. DEVELOPMENT ROADMAP

Build the product in the following phases.

## Phase 1 — Foundation

- Repository Setup.
- Laravel Setup.
- Vue Setup.
- Database Setup.
- Design System.
- Authentication.
- Application Layout.
- Initial Documentation.

## Phase 2 — Discovery Engine

- Nginx Detection.
- PHP Detection.
- PHP-FPM Detection.
- SSL Discovery.
- System Service Discovery.
- Configuration Parser.
- Capability Registry.
- Discovery UI.
- Import Wizard.

## Phase 3 — System Agent

- Go Agent.
- Secure Local IPC.
- Command Allowlist.
- Permission Model.
- Nginx Operations.
- PHP-FPM Operations.
- Integration Tests.

## Phase 4 — Configuration Engine

- Config Builder.
- Template Engine.
- Validation.
- Snapshot.
- Deployment.
- Rollback.
- External Change Detection.

## Phase 5 — Website Management

- Website CRUD.
- Static Website.
- PHP Website.
- Virtual Hosts.
- Website Templates.
- Website Import.
- Quick Setup Wizard.

## Phase 6 — SSL and Reverse Proxy

- ACME.
- Certificate Manager.
- Renewal.
- Reverse Proxy.
- Upstream Manager.
- WebSocket.
- Load Balancing.

## Phase 7 — Advanced Management

- PHP Manager.
- Config Editor.
- Security Manager.
- Service Manager.
- Backup Manager.

## Phase 8 — Monitoring and Logs

- System Metrics.
- Nginx Metrics.
- PHP-FPM Metrics.
- Live Logs.
- Dashboard Charts.
- Notifications.

## Phase 9 — Installer and Production Readiness

- Installer.
- Update Manager.
- Uninstaller.
- Security Hardening.
- Integration Tests.
- Documentation.
- Release Packaging.

---

# 30. ACCEPTANCE CRITERIA

Version 1.0 is not complete until all of the following are true:

- The installer works on supported distributions.
- Existing Nginx installations are detected.
- Existing configurations are discovered.
- Existing PHP versions are detected.
- Existing PHP-FPM pools are discovered.
- Existing SSL certificates are discovered.
- Existing configuration files are preserved.
- Imported configurations can be inspected.
- Websites can be created and managed.
- PHP websites can select installed PHP versions.
- Reverse Proxy can be configured.
- SSL issuance and renewal work.
- Configuration validation works.
- Failed deployment can be recovered.
- External modifications are detected.
- The panel remains independent of Nginx.
- The Agent rejects unauthorized operations.
- Real monitoring data is displayed.
- Audit logs record sensitive operations.
- Backup and restoration work.
- The UI is fully connected to real backend functionality.
- Automated tests pass.
- Installation and administration documentation exists.

---

# 31. STRICT DEVELOPMENT RULES

These rules are mandatory.

1. Do not generate a static mockup instead of a real application.
2. Do not use hardcoded fake server data.
3. Do not create buttons without real functionality.
4. Do not leave critical modules as placeholders.
5. Do not silently ignore errors.
6. Do not use unsafe shell execution.
7. Do not overwrite existing server configurations.
8. Do not assume fixed system paths.
9. Do not assume a single PHP version.
10. Do not assume all Nginx installations use the same configuration structure.
11. Do not assume Nginx Plus functionality is available.
12. Do not remove existing services.
13. Do not automatically upgrade Nginx or PHP.
14. Do not compromise server availability.
15. Do not expose sensitive credentials.
16. Do not skip tests for critical system operations.
17. Do not report simulated success.
18. Do not build unnecessary microservices.
19. Do not sacrifice maintainability for speed.
20. Do not implement all modules as one large controller or component.

For every feature, implement:

- Backend logic.
- API.
- Frontend interface.
- Validation.
- Error handling.
- Tests.
- Documentation.

If a feature cannot be implemented safely, explain the limitation and provide an explicit unavailable state.

---

# 32. HOW YOU MUST START

Before writing large amounts of code:

1. Inspect the existing repository.
2. Identify whether it is empty or contains existing work.
3. Review the project structure.
4. Create `docs/PRODUCT_SPECIFICATION.md` containing this specification.
5. Create `docs/ARCHITECTURE.md`.
6. Create `docs/DEVELOPMENT_ROADMAP.md`.
7. Create `docs/SECURITY_MODEL.md`.
8. Create `docs/DISCOVERY_ENGINE.md`.
9. Create `docs/CONFIGURATION_ENGINE.md`.
10. Create `docs/API_SPECIFICATION.md`.
11. Create a practical implementation checklist.
12. Identify technical risks and dependency requirements.

Do not overwrite existing work without inspection.

After documentation and architecture are ready, start implementing Phase 1.

---

# 33. EXECUTION STRATEGY

Work phase by phase.

For each phase:

1. Explain what will be implemented.
2. Create the required files.
3. Implement the backend.
4. Implement the frontend.
5. Implement system integration where applicable.
6. Run tests.
7. Fix discovered errors.
8. Update documentation.
9. Mark completed tasks in the roadmap.
10. Report remaining tasks honestly.

Do not jump to the next phase while critical tests in the current phase are failing.

Maintain a working repository throughout development.

Do not stop after generating architecture documents.

Do not merely tell me what files should be created.

Actually create and implement them in the repository.

If you encounter a technical limitation, investigate it and choose the safest practical solution.

Never invent successful test results.

If you do not have access to a Linux environment, clearly distinguish tests executed locally from tests that still require a real Linux server.

---

# 34. FINAL PRODUCT VISION

The final result must be a real standalone product called Better Nginx.

A user should be able to install it on an existing Linux server without losing their current Nginx configuration, PHP installations, SSL certificates, or websites.

After installation, Better Nginx must discover the existing environment and present a clear overview.

The administrator should be able to gradually adopt existing configurations into Better Nginx management.

The administrator should also be able to create new websites, configure PHP-FPM, issue SSL certificates, create reverse proxies, inspect logs, monitor system performance, and manage Nginx configurations through a professional graphical interface.

The application must be suitable for both beginners and advanced system administrators.

**The ultimate goal is to make Better Nginx a reliable, production-quality graphical control panel for the complete Nginx ecosystem.**
