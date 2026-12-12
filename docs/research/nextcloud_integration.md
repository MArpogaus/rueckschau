# Integrating an external ML photo-book selector with Nextcloud 35 (read photos, dates, favorites; write tags, albums)

Research date: 2026-12-12. Code facts come from the `stable35` branches of nextcloud/server and nextcloud/photos, from `master` of pulsejet/memories (v11.1.4, 2026-11-12), and from `main` of nextcloud/recognize, cloud-py-api/nc_py_api and nextcloud/HaRP, read as raw files on raw.githubusercontent.com. Table names below omit the default `oc_` prefix unless written out (`oc_memories` = table `memories`).

Version context (for orientation):
- Nextcloud 35 ("Hub 26 Summer"): first beta 2026-08-11. 35.0.1 was released 2026-09-24. 35.0.2 / 34.0.5 / 33.0.10 were planned for 2026-10-15. A 35.0.3 RC exists. — [NC forum: first beta v35](https://help.nextcloud.com/t/first-beta-release-of-nextcloud-hub-26-summer-v35/248008); [35.0.1 release post](https://help.nextcloud.com/t/final-release-of-35-0-1/249921); [RCs 35.0.2/34.0.5/33.0.10](https://help.nextcloud.com/t/rcs-of-35-0-2-34-0-5-33-0-10/250718); [RCs 35.0.3](https://help.nextcloud.com/t/rcs-of-35-0-3-34-0-6-33-0-11/251717)
- NC 35 drops PHP 8.2. Its beta changelog lists a per-photo EXIF editor (date taken, GPS) in the Photos app. — [search summary of NC 35 beta/upgrade notes](https://docs.nextcloud.com/server/stable/admin_manual/release_notes/upgrade_to_35.html) (not fetched in full; treat as secondary)
- Memories v11.1.4 (2026-11-12) supports Nextcloud 34–35 and needs PHP ≥ 8.3. Memories v9.0.1 (2026-09-15) "Requires Nextcloud 34 or later". — [Memories info.xml](https://raw.githubusercontent.com/pulsejet/memories/master/appinfo/info.xml); [Memories CHANGELOG](https://raw.githubusercontent.com/pulsejet/memories/master/CHANGELOG.md)
- Photos app 8.0.0 targets NC 35 only. — [photos stable35 info.xml](https://raw.githubusercontent.com/nextcloud/photos/stable35/appinfo/info.xml)

---

## 1. ExApp / AppAPI: status in NC 32–35, deploy daemons, rootless Podman, nc_py_api, examples, effort

### Takeaway
AppAPI ships with Nextcloud and has been enabled by default since 30.0.1. On NC 35 two Docker-API daemons are supported: HaRP (introduced with NC 32 and recommended) and Docker Socket Proxy (DSP, still supported on ≤35 but dropped in NC 36). Both need a Docker-compatible socket. A rootless Podman socket is "permitted with a warning", but no official rootless-Podman guide exists and community reports are mixed. An ExApp is the most "integrated" path (UI, settings, TaskProcessing, can act as any user). For a once-a-year batch job on a rootless-Podman/quadlet host it is also by far the most expensive path.

### Cited Findings
**Bundling / status**
- "As of Nextcloud version 30.0.1, AppAPI is automatically installed by default." AppAPI and ExApps are optional, and AppAPI can be disabled if no non-PHP apps are used. — [NC 35 admin manual: AppAPI and External Apps](https://docs.nextcloud.com/server/stable/admin_manual/exapps_management/AppAPIAndExternalApps.html)
- In `core/shipped.json`, `app_api` and `webhook_listeners` are listed as shipped and default-enabled in stable30, stable32 and stable35. — [shipped.json stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/core/shipped.json); [stable30](https://raw.githubusercontent.com/nextcloud/server/stable30/core/shipped.json)
- The admin manual calls HaRP "the newer and the **recommended** way to install ExApps". It also says "HaRP is the recommended way to run ExApps, but if you are not able to use it, Docker Socket Proxy is still supported." It describes `manual_install` as "for development or custom use case of manual ExApp installation". — [AppAPI and External Apps](https://docs.nextcloud.com/server/stable/admin_manual/exapps_management/AppAPIAndExternalApps.html)
- Conflicting doc text: the NC 35 "Deployment configurations" page still says "we recommend that you use the AppAPI Docker Socket Proxy or AIO Docker Socket Proxy container". It documents only DSP and HaRP. The only Podman content there is log rotation (`log_driver = "json-file"`, `log_size_max` in `/etc/containers/containers.conf`), and rootless is not mentioned. — [Deployment configurations (NC 35)](https://docs.nextcloud.com/server/stable/admin_manual/exapps_management/DeployConfigurations.html)

**HaRP (2025+)**
- HaRP is "the reverse proxy and deploy daemon for AppAPI since Nextcloud 32" and "replaces the Docker Socket Proxy (DSP)". It deploys ExApps to Docker Engines (local, or remote over FRP) or to Kubernetes (`HP_K8S_ENABLED=true`, where bind mounts are not supported). — [HaRP README](https://raw.githubusercontent.com/nextcloud/HaRP/main/README.md)
- DSP timeline: "Nextcloud 36 no longer deploys ExApps with DSP; on Nextcloud 35 and older an ExApp with HaRP support also works with DSP". "Nextcloud 36 no longer manages Docker daemons without HaRP: Docker Socket Proxy (DSP) daemons … and daemons on a Docker socket such as `/var/run/docker.sock`." Existing ExApps keep running, but install, update and test-deploy are refused. — [HaRP README](https://raw.githubusercontent.com/nextcloud/HaRP/main/README.md)
- HaRP ports and variables: 8780 (ExApps over HTTP, `HP_EXAPPS_ADDRESS`), 8781 (HTTPS), 8782 (FRP, `HP_FRP_ADDRESS`). `HP_SHARED_KEY` is required. `NC_INSTANCE_URL`, `HP_TRUSTED_PROXY_IPS`, `HP_DOCKER_ENGINE_PORTS` (default 24000–24099). The reverse proxy must "Forward `/exapps/` of your Nextcloud domain to HaRP's `HP_EXAPPS_ADDRESS`", with a read timeout of 1800 s. — [HaRP README](https://raw.githubusercontent.com/nextcloud/HaRP/main/README.md)
- Rootless: "the sockets of rootless Docker and Podman (`/run/user/<uid>/...`) are permitted with a warning". HaRP's default bind-mount deny list for ExApps includes `/run`, `/var/run`, `/var/lib/containers/storage/volumes` and the podman/docker sockets. `HP_EXAPP_BIND_MOUNTS_ALLOWED` / `_DENIED` / `_ENFORCE_ALL` control which host paths an ExApp may mount. — [HaRP README](https://raw.githubusercontent.com/nextcloud/HaRP/main/README.md)
- On a Podman engine, HaRP requests GPUs as CDI device `nvidia.com/gpu=all`. This needs Podman ≥ 5.4 and is not relevant for CPU-only setups. — [HaRP README](https://raw.githubusercontent.com/nextcloud/HaRP/main/README.md)
- ExApps must be adapted to HaRP: they need "the `start.sh` entrypoint from `exapps_dev` and the FRP client in the image, version 0.71.1". AppAPI sends route verbs to HaRP from 33.0.11, 34.0.6 and 35.0.3 on. — [HaRP README](https://raw.githubusercontent.com/nextcloud/HaRP/main/README.md)

**DSP + Podman**
- The DSP README has a "Podman rootless" example. It mounts `/run/user/1000/podman/podman.sock` as `/var/run/docker.sock` with `--net host --privileged`. Its `NC_AUTOSTART_CONTAINERS` option is described as "useful for Podman users". — [docker-socket-proxy README](https://raw.githubusercontent.com/nextcloud/docker-socket-proxy/main/README.md)

**Community experience with Podman (2026)**
- Blog post (2026-06-10): HaRP on Podman via `systemctl enable --now podman.socket`, with `-v /run/user/$(id -u)/podman/podman.sock:/var/run/docker.sock`, `--security-opt label=disable`, `--userns=keep-id` and the image `ghcr.io/nextcloud/nextcloud-appapi-harp:release`. It does not cover ExApp deployment or any problems. — [geno.is: Nextcloud App Api](https://geno.is/nextcloud-app-api/)
- Forum thread (2026-08-09): NC 34.0.2-fpm-alpine with rootless Podman (uid 1001) and HaRP mounting `%t/podman/podman.sock:/var/run/docker.sock:z`. The pull returned 200, then create failed with "no such image: ghcr.io/nextcloud/test-deploy:release-cpu: image not known". Suspected causes: different image storage, or a missing `:release-cpu` tag (an AppAPI bug). Unresolved. — [NC forum: Podman: HaRP obscurity](https://help.nextcloud.com/t/podman-harp-obsucrity/247908)
- NethServer 8 (a rootless-Podman platform) has an issue and PR to support ExApps through the Podman socket via HaRP. Per the search summary, the PR disables SELinux labelling for HaRP only, and the issue author still had to verify the minimum Podman API version. — [ns8-nextcloud-next issue #4](https://github.com/stephdl/ns8-nextcloud-next/issues/4); [PR #5](https://github.com/stephdl/ns8-nextcloud-next/pull/5) (seen via search snippets only)

**ExApp mechanics**
- `info.xml` needs an `<external-app>` block with a `docker-install` section (`registry`, `image`, `image-tag`). The backend can be in any language. "the websocket connections are not supported" by the AppAPI proxy. AppAPI creates the volume `nc_app_<app_id>_data`, exposed as `APP_PERSISTENT_STORAGE`. The frontend loads only for a TopMenu entry. — [ExApp overview (NC 35 dev manual)](https://docs.nextcloud.com/server/stable/developer_manual/exapp_development/development_overview/ExAppOverview.html)
- Environment passed to ExApps: `AA_VERSION`, `APP_SECRET`, `APP_ID`, `APP_DISPLAY_NAME`, `APP_VERSION`, `APP_HOST`, `APP_PORT` (randomly selected), `APP_PERSISTENT_STORAGE`, `NEXTCLOUD_URL`. Daemon registration: `occ app_api:daemon:register <name> <display-name> <accepts-deploy-id> <protocol> <host> <nextcloud_url>`. ExApp registration: `occ app_api:app:register [--info-xml|--json-info] <appid> <daemon-config-name>`. With `manual-install`, "App deployment/startup should be done by the developer". The docs also state "For now, only the Docker daemon `accepts-deploy-id: docker-install` is supported" for production. — [ExApp Deployment tech details](https://docs.nextcloud.com/server/stable/developer_manual/exapp_development/tech_details/Deployment.html)
- Auth: ExApp→NC requests carry `AUTHORIZATION-APP-API` = base64 of `userid:secret`, plus `EX-APP-ID`, `EX-APP-VERSION` and `AA-VERSION`. AppAPI validates the secret, checks the user is non-empty and active, then "sets that user as active". For ExApp requests NC skips CORS protection and 2FA, and rate limiting is not applied. — [ExApp Authentication](https://docs.nextcloud.com/server/stable/developer_manual/exapp_development/tech_details/Authentication.html)
- AppAPI OCS APIs for ExApps: Logging, AppConfig, Preferences, ExApp, Routes, Misc OCS, File Actions Menu, Top Menu Entry, Declarative Settings, Notifications, Events Listener, OCC Command, Talk bots, Other OCS. — [AppAPI Nextcloud APIs index](https://docs.nextcloud.com/server/stable/developer_manual/exapp_development/tech_details/api/index.html)
- The AppAPI Events Listener supports only `node_event` (NodeCreated/Touched/Written/Deleted/Renamed/CopiedEvent). Registration is `POST /apps/app_api/api/v1/events_listener` with `eventType`, `actionHandler`, `eventSubtypes`. Delivery is asynchronous. — [events_listener API](https://docs.nextcloud.com/server/stable/developer_manual/exapp_development/tech_details/api/events_listener.html)

**nc_py_api (ExApp + client library)**
- Latest is 0.31.0 (2026-11-13). It needs Python ≥ 3.11, was tested against NC 33/34/35, and "Nextcloud 32 is no longer tested". Since 0.30.0 the sync API is being removed: sync `Nextcloud`/`NextcloudApp` emit DeprecationWarning, and users should migrate to `AsyncNextcloud`/`AsyncNextcloudApp`. — [PyPI nc-py-api](https://pypi.org/project/nc-py-api/); [nc_py_api CHANGELOG](https://raw.githubusercontent.com/cloud-py-api/nc_py_api/main/CHANGELOG.md); [README](https://raw.githubusercontent.com/cloud-py-api/nc_py_api/main/README.md)
- `NextcloudApp` adds `appconfig_ex`, `preferences_ex`, `ui` (`files_dropdown_menu`, `top_menu`, `resources`, `settings` = declarative settings), `providers.task_processing`, `occ_commands`, `set_user(user_id)` ("Changes current User ID"), `users_list()`, `set_init_status()` and `log()`. Both client classes have `webhooks` (register/list/unregister webhook_listeners entries). — [nc_py_api nextcloud.py](https://raw.githubusercontent.com/cloud-py-api/nc_py_api/main/nc_py_api/nextcloud.py); wheel modules `ex_app/ui/*.py`, `ex_app/providers/task_processing.py`, `webhooks.py` in [nc-py-api 0.31.0 wheel](https://pypi.org/project/nc-py-api/0.31.0/)
- The TaskProcessing provider API uses `/ocs/v2.php/taskprocessing/tasks_provider/next`, `next_batch`, `{id}/progress`, `{id}/file` and `{id}/result`. — [nc-py-api 0.31.0 wheel, ex_app/providers/task_processing.py](https://pypi.org/project/nc-py-api/0.31.0/)
- Minimal skeleton: FastAPI + `AppAPIAuthMiddleware` + `set_handlers(app, enabled_handler)` + `run_app(...)`, about 20 lines. — [nc_py_api README](https://raw.githubusercontent.com/cloud-py-api/nc_py_api/main/README.md)
- Since NC 33 the recommended AI task worker is `occ taskprocessing:worker` instead of `background-job:worker`. — [Upgrade to NC 33](https://docs.nextcloud.com/server/stable/admin_manual/release_notes/upgrade_to_33.html)

**Existing ExApps doing image ML on user files**
- `recognize_backend` ExApp, used by Recognize ≥ v13 on NC ≥ 35: "registers one TaskProcessing provider per classification task type", and Recognize hands it batches of up to 500 files per task. Models: ConvNeXt V2 for objects, InsightFace `buffalo_l` for faces, AST for audio, VideoMAE for video; landmarks stay on Node.js. It is linux/amd64 only, uses about 9 GB of image plus about 3 GB of weights, needs at least ~8 GB RAM, and needs huggingface.co access. On CPU, "expect slow performance". Face detections are not interchangeable with the Node.js backend. — [NC 35 admin manual: App Recognize](https://docs.nextcloud.com/server/stable/admin_manual/ai/app_recognize.html)
- Other image-related ExApps documented in the admin manual include local OCR (`ocr_paddle`). — [App: ocr_paddle](https://docs.nextcloud.com/server/stable/admin_manual/ai/app_ocr_paddle.html) (title seen via search only)
- The admin FAQ says "our AI apps require GPUs with CUDA support to function at this time", and "each ExApp container can only be used for one Nextcloud instance at a time". — [AppAPI and External Apps](https://docs.nextcloud.com/server/stable/admin_manual/exapps_management/AppAPIAndExternalApps.html)

### Inferences
- ExApp containers are created by HaRP/DSP through the Podman API as plain containers outside the pod and outside quadlet/systemd. That clashes with the Ansible + quadlet declarative model: lifecycle, restart after reboot (hence DSP's `NC_AUTOSTART_CONTAINERS`), and volumes become AppAPI-managed. Exposing the rootless Podman socket to HaRP effectively gives it full control of all containers of that user, Nextcloud included.
- The `manual_install` daemon is the only ExApp variant that fits quadlets cleanly. You run the ExApp container yourself as a quadlet (`APP_ID`, `APP_SECRET`, `APP_PORT`, `NEXTCLOUD_URL` as env) and register it with `occ app_api:app:register <id> manual_install --json-info '{…}'`. No socket exposure and no HaRP are needed, but it is officially positioned as dev/custom. It is unclear whether NC 36 keeps it (see Gaps).
- Building a minimal ExApp would mean: info.xml, a Python FastAPI app with nc_py_api (async), a Dockerfile (plus FRP/start.sh for HaRP), image hosting, AppAPI daemon setup and a `/exapps/` reverse-proxy route. Realistically that is several days for a first ExApp, plus maintenance as AppAPI/HaRP keep changing (e.g. the DSP removal in NC 36 and HaRP 0.4.6 bind-mount rules). The benefit (in-NC UI, act-as-any-user, TaskProcessing integration) matters little for a once-a-year, single-admin batch job.
- An ExApp can still get direct, fast file access by bind-mounting the data dir read-only through deploy options (`--mount`), subject to `HP_EXAPP_BIND_MOUNTS_*`. Rootless uid mapping of `www-data`-owned files would need care.

### Gaps
- No official Nextcloud documentation for HaRP or DSP on **rootless Podman** was found. The minimum Podman API version required by AppAPI/HaRP is undocumented (the NS8 issue lists it as open).
- Not verified whether the `manual-install` daemon type keeps working in NC 36. The HaRP README only says Docker daemons without HaRP are no longer managed.
- No third-party (non-Nextcloud-GmbH) ExApp doing photo scoring or aesthetics was found for 2025–2026.

---

## 2. External worker options and their authentication

### Takeaway
Four non-ExApp paths exist, and all work with rootless Podman because they need no container socket:
- (a) WebDAV/OCS with an app password via nc_py_api. It has favorites and system-tag helpers but no Photos-album helper, and it is per-user.
- (b) PHP in the Nextcloud context (`lib/base.php`) using OCP APIs. Fully privileged, any user, batchable; already proven in the Recognize worker container.
- (c) occ: NC ≥ 32 has `tag:files:add/delete/delete-all` plus `tag:add/list/edit/delete`. There is no occ command for favorites or albums.
- (d) webhook_listeners (bundled) for file events. This is not needed for a yearly batch.

### Cited Findings
**(a) WebDAV/OCS via nc_py_api (app password)**
- `files.list_by_criteria(properties=["favorite"], tags=[…])` sends a WebDAV `REPORT` to the user's DAV root with `oc:filter-files`/`oc:filter-rules` (`<oc:favorite>1</oc:favorite>`, `<oc:systemtag>ID</oc:systemtag>`). `files.setfav(path, value)` sends `PROPPATCH` of `oc:favorite`. `files.find(req, path)` uses DAV `SEARCH` (keys "name", "mime", "last_modified", "size", "favorite", "fileid"). `files.by_id(file_id)` also exists. — [nc_py_api files.py](https://raw.githubusercontent.com/cloud-py-api/nc_py_api/main/nc_py_api/files/files.py); [request builder in 0.31.0 wheel `files/_files.py`](https://pypi.org/project/nc-py-api/0.31.0/)
- System tags in nc_py_api: `list_tags`, `get_tags(file_id)`, `create_tag(name, user_visible, user_assignable)` (POST `/systemtags`), `tag_by_name`, `assign_tag`/`unassign_tag` (PUT/DELETE `/systemtags-relations/files/{fileid}/{tagid}`), `update_tag`, `delete_tag`. — [nc_py_api files.py](https://raw.githubusercontent.com/cloud-py-api/nc_py_api/main/nc_py_api/files/files.py)
- The nc_py_api package has no Photos/album module (no module name contains "photo" or "album"). — [nc-py-api 0.31.0 wheel](https://pypi.org/project/nc-py-api/0.31.0/)
- Server side (NC 35): the REPORT `filter-files` handles `oc:favorite` (via `ITagManager->load('files')->getFavorites()`), `oc:systemtag` (via `searchBySystemTag`, with an intersection for several tags) and circles. An empty filter is rejected ("Missing filter-rule block in request"). — [FilesReportPlugin.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/apps/dav/lib/Connector/Sabre/FilesReportPlugin.php)
- DAV SEARCH searchable properties include `getlastmodified`, `creationdate`, `upload_time`, `oc:favorite`, `oc:fileid`, owner-id, size, and all *indexed* file-metadata keys as `nc:metadata-<key>`. — [FileSearchBackend.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/apps/dav/lib/Files/FileSearchBackend.php)
- The Photos app writes metadata `photos-original_date_time` as an *indexed* int. Fallback chain: EXIF `DateTimeOriginal` (+`OffsetTimeOriginal`), then a date parsed from the filename (regex), then mtime, then upload time. It can therefore be used in DAV SEARCH date-range queries (`nc:metadata-photos-original_date_time`). — [OriginalDateTimeMetadataProvider.php (photos stable35)](https://raw.githubusercontent.com/nextcloud/photos/stable35/lib/Listener/OriginalDateTimeMetadataProvider.php)
- Official WebDAV docs: "all favorites for a user can be found by sending the request to `remote.php/dav/files/user`" (REPORT, recursive). PROPPATCH `oc:favorite` 1/0 sets or unsets. `oc:fileid` is "The unique id for the file within the instance". — [WebDAV basic APIs (NC 35 dev manual)](https://docs.nextcloud.com/server/stable/developer_manual/client_apis/WebDAV/basic.html)
- Preview over HTTP by file id: `GET /index.php/core/preview?fileId=…&x=…&y=…&a=1` (NoAdminRequired, NoCSRFRequired). — [core PreviewController stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/core/Controller/PreviewController.php)

**(b) PHP in the Nextcloud context (OCP APIs)**
- `ISystemTagManager::createTag(string $tagName, bool $userVisible, bool $userAssignable, ?IUser $user = null)`, `getTag(name, userVisible, userAssignable)`, `getAllTags()`, `getTagsByIds()`. — [ISystemTagManager.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/public/SystemTag/ISystemTagManager.php)
- `ISystemTagObjectMapper::assignTags(string $objId, string $objectType, $tagIds)`, `unassignTags`, `getTagIdsForObjects`, `getObjectIdsForTags($tagIds, $objectType, $limit, $offset)`, `haveTag`, `setObjectIdsForTag(tagId, objectType, objectIds)` (since 31) and `assignGeneratedByAITag()` (since 34.0.0). — [ISystemTagObjectMapper.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/public/SystemTag/ISystemTagObjectMapper.php)
- Favorites: `ITagManager::load($type, $defaultTags = [], $includeShared = false, $userId = null)` returns an `ITags` instance for *any* given user ID. `ITags::getFavorites()`, `addToFavorites($objid)`, `removeFromFavorites($objid)`, `tagAs()`. `tagAs` with the favorite tag dispatches `NodeAddedToFavorite`, and throws if the node is not found in that user's folder. — [TagManager.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/TagManager.php); [Tags.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/Tags.php)
- Photos albums have no OCP interface. The implementation is `OCA\Photos\Album\AlbumMapper` (`create(userId, name, location, filters)`, `getByName(name, user)`, `addFile(albumId, fileId, owner)`, `removeFile`, `getForUser`, `getForUserAndFile`), an internal class of the Photos app. — [AlbumMapper.php (photos stable35)](https://raw.githubusercontent.com/nextcloud/photos/stable35/lib/Album/AlbumMapper.php)

**(c) occ commands (NC 35)**
- Core: `tag:list`, `tag:add`, `tag:edit`, `tag:delete`, `preview:generate` (takes a path or fileid, `--size` repeatable, `--crop`, `--mode`), `taskprocessing:*` and `migrations:preview`. — [core/register_command.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/core/register_command.php); [Preview/Generate.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/core/Command/Preview/Generate.php)
- systemtags app (present in stable32, stable33, stable34, stable35; absent in stable31): `tag:files:add`, `tag:files:delete`, `tag:files:delete-all`. — [systemtags info.xml stable32](https://raw.githubusercontent.com/nextcloud/server/stable32/apps/systemtags/appinfo/info.xml); [stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/apps/systemtags/appinfo/info.xml); [stable31 (no commands)](https://raw.githubusercontent.com/nextcloud/server/stable31/apps/systemtags/appinfo/info.xml)
- `occ tag:files:add <target> <tags> <access>`: target is a "file id or path". Tags are comma-separated. Access is `public` (visible+assignable), `restricted` (visible, not assignable) or `invisible`. It creates the tag if missing, then calls `ISystemTagObjectMapper::assignTags((string)$node->getId(), 'files', $tagId)`. — [Command/Files/Add.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/apps/systemtags/lib/Command/Files/Add.php)
- The `files` app's occ commands (scan, get, put, copy, move, list, …) contain no favorite command. — [apps/files info.xml stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/apps/files/appinfo/info.xml)
- Memories has its own occ `memories:index` (plus `--path`/`-f`/`--clear` options) and `memories:places-setup`. — [Memories CHANGELOG](https://raw.githubusercontent.com/pulsejet/memories/master/CHANGELOG.md)

**(d) webhook_listeners**
- Bundled (enable with `occ app:enable webhook_listeners`), version 2.0.0 in stable35.
- Registration is through OCS `POST /ocs/v2.php/apps/webhook_listeners/api/v1/webhooks`, admin or delegated admin only. Parameters: `httpMethod`, `uri`, `event` (FQCN), `eventFilter` (Mongo-style), `userIdFilter`, `headers`, `authMethod` ("none"|"header"), `authData`, `tokenNeeded` ({user_ids, user_roles}).
- `occ webhook_listeners:list` lists webhooks.
- — [WebhooksController.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/apps/webhook_listeners/lib/Controller/WebhooksController.php); [webhook_listeners info.xml](https://raw.githubusercontent.com/nextcloud/server/stable35/apps/webhook_listeners/appinfo/info.xml)
- Events: NodeCreated/Written/Touched/Deleted/Copied/Renamed/RestoredEvent (+ Before*), system tags, calendar, mail, and others. The payload has `event`, `user`, `time`, and `event.node.id` / `event.node.path`. Dispatch runs via background jobs ("every 5 minutes" by default). The docs recommend at least four `background-job:worker` processes for `OCA\WebhookListeners\BackgroundJobs\WebhookCall`. — [NC 35 admin manual: webhook_listeners](https://docs.nextcloud.com/server/stable/admin_manual/webhook_listeners/index.html)

### Inferences
- For a yearly batch, the cheapest writer is (b) or (c) run inside the existing Recognize worker container, which already boots `lib/base.php`. Fetch services with `\OCP\Server::get(\OCP\SystemTag\ISystemTagManager::class)` and the like, avoiding the deprecated `\OC::$server`. One PHP script can tag 500 files in a single process; `occ tag:files:add` per file pays the full bootstrap each call (still acceptable for 500 files once a year).
- Path (a) is the most "upgrade-safe" because it uses only public HTTP APIs. It needs an app password per user whose favorites or albums it touches, and album creation needs hand-written DAV (`MKCOL`/`COPY`, see §5) because nc_py_api has no album API.
- webhook_listeners is unnecessary for a once-a-year batch. It would only matter for incremental scoring of new uploads.

### Gaps
- Not verified whether Memories' internal JSON API (`/apps/memories/api/days`, `/api/days/{id}`, `/api/clusters/{backend}`, `PATCH /api/tags/set/{id}`) accepts app-password Basic auth from scripts. It is undocumented as a public API. — routes seen in [Memories routes.php](https://raw.githubusercontent.com/pulsejet/memories/master/appinfo/routes.php)

---

## 3. Favorites: storage, per-user semantics, how to read and write

### Takeaway
Favorites are per-user rows in `oc_vcategory` (category `_$!<Favorite>!$_`, `type='files'`, `uid`) and `oc_vcategory_to_object` (`objid` = fileid, `categoryid`, `type`). Memories reads them with exactly this join and writes them with WebDAV PROPPATCH `oc:favorite`. Use SQL or REPORT to read and an OCP/DAV call to write; avoid raw SQL writes because they skip events.

### Cited Findings
- `ITags::TAG_FAVORITE = '_$!<Favorite>!$_'`. — [ITags.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/public/ITags.php)
- `Tags.php` uses `TAG_TABLE = 'vcategory'` and `RELATION_TABLE = 'vcategory_to_object'`. `tagAs()` inserts (`objid`, `categoryid`, `type`), ignores unique-constraint violations, and for favorites dispatches `NodeAddedToFavorite` (user, objid, path). `addToFavorites()` creates the favorite category for the user if missing. — [Tags.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/Tags.php)
- `TagManager::getUsersFavoritingObject()` joins `vcategory_to_object o` with `vcategory c` on `o.categoryid = c.id` and selects `uid`, showing favorites are per user. — [TagManager.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/TagManager.php)
- Memories favorite filter: `INNER JOIN vcategory_to_object vcoi ON vcoi.objid = m.fileid AND vcoi.categoryid IN (SELECT id FROM vcategory WHERE type='files' AND uid=:uid AND category=ITags::TAG_FAVORITE)`. — [Memories TimelineQueryFilters.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Db/TimelineQueryFilters.php)
- Memories sets favorites via WebDAV `PROPPATCH` with `oc:favorite` '1'/'0' on the file path (copied from the Photos app pattern), with 10 requests in parallel. — [Memories src/services/dav/favorites.ts](https://raw.githubusercontent.com/pulsejet/memories/master/src/services/dav/favorites.ts)
- REPORT for favorites, nc_py_api `list_by_criteria(["favorite"])` and `setfav()`: see §2(a). — [WebDAV basic APIs](https://docs.nextcloud.com/server/stable/developer_manual/client_apis/WebDAV/basic.html); [nc_py_api files.py](https://raw.githubusercontent.com/cloud-py-api/nc_py_api/main/nc_py_api/files/files.py)

### Inferences
- Read all favorites of user `alice` with ids and paths (PostgreSQL):
  ```sql
  SELECT o.objid AS fileid, f.path, s.id AS storage
  FROM oc_vcategory c
  JOIN oc_vcategory_to_object o ON o.categoryid = c.id AND o.type = 'files'
  JOIN oc_filecache f ON f.fileid = o.objid
  JOIN oc_storages s ON s.numeric_id = f.storage
  WHERE c.uid = 'alice' AND c.type = 'files' AND c.category = '_$!<Favorite>!$_';
  ```
  `f.path` is relative to the storage (e.g. `files/Photos/2025/img.jpg` in `home::alice`). For files shared *to* alice, it is the owner's storage and path.
- Join this with `oc_memories` (§4) to get `datetaken` and year per favorite. This is the label set ("used in a previous photo book").
- Writing favorites should go through `ITagManager->load('files', [], false, $uid)->addToFavorites($fileId)` (PHP) or PROPPATCH (DAV as that user). A raw SQL INSERT would skip the `NodeAddedToFavorite` event and any caches. The design ("user favorites the final picks themselves") makes tool-side favorite writes unnecessary anyway.

### Gaps
- No evidence that NC 33–35 changed favorite storage. Code in stable35 still uses vcategory. Nothing found on a planned migration.

---

## 4. Memories app: tables, datetaken derivation, date-range queries, tags/albums/faces

### Takeaway
`oc_memories` is a per-file index (unique `fileid`, no user column). It holds `datetaken` (local wall-clock time stored as if UTC), `dayid`, `epoch` (true UTC), `w`/`h`, `exif` JSON, `lat`/`lon`, `liveid`, `isvideo`, `pano`, `parent` (folder fileid) and `indexed_at`. That makes it the best single source for "photos of year X with dimensions/EXIF/GPS". Memories shows user-visible system tags (therefore Recognize tags and any custom tag), Photos-app albums (same tables), and Recognize face clusters.

### Cited Findings
**Schema (migrations, 2022–2026)**
- `memories` was created with `id` (PK), `datetaken` (DATETIME), `fileid` (BIGINT), `dayid` (INT), `isvideo` (BOOL) and `mtime` (BIGINT). A planned `uid` column was dropped. Indexes: `memories_dayid_index`, unique `memories_fileid_index`. — [Version000000Date20220812163631](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version000000Date20220812163631.php); [Version200000Date20220924015634](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version200000Date20220924015634.php)
- Columns added over time:
  - `w`, `h` — [Version400000](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version400000Date20221015121115.php)
  - `objectid` (string, indexed; for joining `systemtag_object_mapping.objectid`) — [Version400503](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version400503Date20221101033144.php)
  - `exif` (text) — [Version400604](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version400604Date20221107205439.php)
  - `video_duration` — [Version400700](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version400700Date20221110030909.php)
  - `liveid` plus table `memories_livephoto` (liveid, fileid, mtime, later orphan) — [Version400800](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version400800Date20221122105007.php)
  - `orphan` — [Version401000](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version401000Date20230118043813.php)
  - `lat`, `lon` (DECIMAL), `mapcluster` plus table `memories_mapclusters` — [Version401100Date20230208181533](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version401100Date20230208181533.php)
  - `memories_places` (fileid, osm_id, mark) and `memories_planet` (osm_id, name, admin_level, other_names) — [Version401100Date20230206002744](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version401100Date20230206002744.php)
  - `epoch` (BIGINT) — [Version505000](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version505000Date20230821044807.php)
  - `buid` — [Version505004](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version505004Date20231004200012.php)
  - `memories_failures` — [Version602003](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version602003Date20240310203729.php)
  - `memories_covers` — [Version603001](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version603001Date20240312031923.php)
  - `parent` (BIGINT) + index (parent, dayid, fileid) — [Version800000](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version800000Date20240329060325.php)
  - `pano` (INT, Oct 2026) — [Version900004Date20261005](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version900004Date20261005000000.php)
  - `indexed_at` (BIGINT, Oct 2026) — [Version900006Date20261016](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version900006Date20261016000000.php)
- NC 35 compatibility code inside a migration: "NC35 wrapper takes a type name, older Doctrine column a Type instance". — [Version505001](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version505001Date20230828155021.php)

**How datetaken is derived**
- `parseExifDate`: `SubSecDateTimeOriginal` → `DateTimeOriginal` → `SubSecCreateDate` → `CreateDate`. Videos prefer `ContentCreateDate` → `CreationDate` → `CreateDate`. Timezone comes from `OffsetTimeOriginal` → `OffsetTime` → `LocationTZID`, else UTC. Dates before 1800 and the 1904-01-01 QuickTime zero date are rejected. — [Memories lib/Exif.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Exif.php)
- `getDateTaken`: if there is no valid EXIF date, Memories falls back to the file **mtime**, interpreted in the system `default_timezone` / `TZ`. — [Memories lib/Exif.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Exif.php)
- `LocationTZID` is set from GPS during indexing (`processExifLocation`), which needs `occ memories:places-setup`. Memories stores "the date taken in the database as UTC (local date) only". `epoch` = real UTC timestamp, also written into the exif JSON as `DateTimeEpoch`. `dayid = floor(dateLocalUtc / 86400)`. — [Memories lib/Db/TimelineWrite.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Db/TimelineWrite.php); [CHANGELOG note on GPS timezone](https://raw.githubusercontent.com/pulsejet/memories/master/CHANGELOG.md)
- Columns written per file: `fileid`, `objectid`, `dayid`, `datetaken`, `epoch`, `indexed_at`, `isvideo`, `video_duration`, `w`, `h`, `exif`, `liveid`, `lat`, `lon`, `mapcluster`, `buid`, `parent`, `pano`. — [TimelineWrite.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Db/TimelineWrite.php)

**Tags, albums, faces in Memories**
- Tags view: `systemtag_object_mapping stom` is joined on `stom.objectid = m.objectid`. Only tags with `systemtag.visibility = 1` are listed. Tags require the `systemtags` app to be enabled. — [TagsBackend.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/ClustersBackend/TagsBackend.php); [Memories SystemConfig.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Settings/SystemConfig.php)
- Recognize creates its object tags via `createTag($name, true, true)` (user-visible + user-assignable), so they appear in Memories' Tags view. The marker tag "Tagged by recognize v3.0.0" is invisible (`false, false`). — [recognize TagManager.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Service/TagManager.php); [Recognize admin doc: tags "end up as ordinary system tags", shown under "Tags" in Memories](https://docs.nextcloud.com/server/stable/admin_manual/ai/app_recognize.html)
- Albums: Memories uses the Photos app's tables `photos_albums`, `photos_albums_files`, `photos_albums_collabs`, and needs the `photos` app enabled. — [AlbumsQuery.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Db/AlbumsQuery.php); [AlbumsBackend.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/ClustersBackend/AlbumsBackend.php); [SystemConfig.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Settings/SystemConfig.php)
- Faces: Memories joins `recognize_face_detections rfd` (`rfd.file_id = m.fileid`, `rfd.user_id`, `rfd.cluster_id`, `x`/`y`/`width`/`height`) with `recognize_face_clusters rfc` (`id`, `user_id`, `title`). `cluster_id = -1` means unclustered. Faces need the recognize app setting `faces.enabled = 'true'`. — [RecognizeBackend.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/ClustersBackend/RecognizeBackend.php); [SystemConfig.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Settings/SystemConfig.php)
- Recognize entities: `FaceDetection` (fileId, userId, x, y, height, width, **faceVector** (json), clusterId, threshold) in table `recognize_face_detections`, and `FaceCluster` (title, userId) in table `recognize_face_clusters`. — [FaceDetection.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Db/FaceDetection.php); [FaceDetectionMapper.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Db/FaceDetectionMapper.php); [FaceClusterMapper.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Db/FaceClusterMapper.php)
- Recognize `main` is now 14.0.0-dev for NC 36. The recognize_backend ExApp needs Recognize ≥ 13 on NC ≥ 35. — [recognize info.xml](https://raw.githubusercontent.com/nextcloud/recognize/main/appinfo/info.xml); [Recognize admin doc](https://docs.nextcloud.com/server/stable/admin_manual/ai/app_recognize.html)
- Recent Memories features relevant here: a bundled VIPS decoder (v11.0.2, 2026-11-04) with RAW and AVIF support that "takes priority over Imagick/Imaginary", and "Refresh Metadata" for selected photos (v10.0.0). — [Memories CHANGELOG](https://raw.githubusercontent.com/pulsejet/memories/master/CHANGELOG.md)

### Inferences
- Photos of 2026 for user alice (own storage), with labels:
  ```sql
  SELECT m.fileid, m.datetaken, m.epoch, m.w, m.h, m.lat, m.lon, m.liveid, m.exif, f.path,
         (fav.objid IS NOT NULL) AS is_favorite
  FROM oc_memories m
  JOIN oc_filecache f ON f.fileid = m.fileid
  JOIN oc_storages s ON s.numeric_id = f.storage AND s.id = 'home::alice'
  LEFT JOIN (SELECT o.objid FROM oc_vcategory c JOIN oc_vcategory_to_object o ON o.categoryid = c.id
             WHERE c.uid='alice' AND c.type='files' AND c.category='_$!<Favorite>!$_') fav ON fav.objid = m.fileid
  WHERE m.isvideo = false AND m.datetaken >= '2026-01-01' AND m.datetaken < '2027-01-01'
    AND f.path LIKE 'files/Photos/%';
  ```
  Equivalently, `m.dayid BETWEEN 20454 AND 20818` (days since 1970-01-01 for 2026-01-01 and 2026-12-31, computed). Live-photo video parts sit in `memories_livephoto`, not in `memories`. Rows with `orphan = true` should probably be excluded. The exact semantics of `orphan` were not checked.
- Because `oc_memories` has no user column, user scoping must come from `oc_filecache`/`oc_storages` (or `oc_mounts` for shares). Memories itself scopes by folder (`parent`).
- Recognize `face_vector` embeddings and cluster titles (person names) are ready-made features ("who is in the picture") for the ranking model, readable by SQL. Embedding dimension depends on the backend (Node.js vs. InsightFace) and was not verified.
- Schema drift risk is real: Memories added columns and indexes in Sept–Nov 2026 (v9–v11). A reader should select explicit columns and check `oc_appconfig` (`memories`/`installed_version`) at startup.

### Gaps
- Whether Memories also parses dates from filenames (the Photos app does) was not found in `getDateTaken`. It appears to use only EXIF, then mtime.

---

## 5. Albums: Photos-app storage, DAV endpoint, programmatic creation/adding, sharing; Memories uses the same

### Takeaway
Albums live in `oc_photos_albums` (album_id, user, name, location, created, last_added_photo, filters), `oc_photos_albums_files` (album_file_id, album_id, file_id, added, owner) and `oc_photos_albums_collabs` (album_id, collaborator_id, collaborator_type). Create an album with `MKCOL /remote.php/dav/photos/<uid>/albums/<name>`, add files with `COPY <file DAV path>` → `…/albums/<name>/<basename>`, and share by PROPPATCH `nc:collaborators`. Memories uses exactly these tables and DAV calls, so an album created by the tool appears in both Memories and Photos.

### Cited Findings
- `AlbumMapper::create(userId, name, location = '', filters = null)` inserts into `photos_albums` (user, name, location, created, last_added_photo = -1, filters). `addFile(albumId, fileId, owner)` inserts into `photos_albums_files` (album_id, file_id, added, owner) and updates `last_added_photo`. A duplicate raises `AlreadyInAlbumException`. Deletion also clears `photos_albums_collabs`. — [AlbumMapper.php (photos stable35)](https://raw.githubusercontent.com/nextcloud/photos/stable35/lib/Album/AlbumMapper.php)
- The DAV `AlbumRoot` implements `copyInto()` (adds by source file id and owner UID), `setCollaborators()` and `setFilters()`. `PhotosHome` exposes the children `albums`, `sharedalbums` and places. — [AlbumRoot.php](https://raw.githubusercontent.com/nextcloud/photos/stable35/lib/Sabre/Album/AlbumRoot.php); [PhotosHome.php](https://raw.githubusercontent.com/nextcloud/photos/stable35/lib/Sabre/PhotosHome.php)
- Memories DAV usage:
  - Album path `/photos/${uid}/albums/${name}`, or `/photos/${uid}/sharedalbums/${name} (${owner})` for albums shared with the user.
  - `createAlbum` = `createDirectory` (MKCOL).
  - `addToAlbum` = `copyFile(f.originalFilename, ${albumPath}/${f.basename})`, where HTTP 409 means "already exists, all good".
  - Album properties are set with PROPPATCH `nc:location` and `nc:collaborators` (JSON).
  - — [Memories src/services/dav/albums.ts](https://raw.githubusercontent.com/pulsejet/memories/master/src/services/dav/albums.ts)
- Memories album queries join `photos_albums pa`, `photos_albums_files paf` (`paf.file_id`, `paf.owner`, `paf.album_file_id`) and `photos_albums_collabs pc` (`pc.collaborator_id`). — [Memories AlbumsQuery.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Db/AlbumsQuery.php)
- Photos (NC 35) also has filter-based ("smart") albums. Registered filters: `DateRangeFilter`, `NameFilter`, `PlacesFilter`. There is **no tag filter**. Results are capped by a `SearchQuery(..., 1000, ...)`. Files from shares with download disabled are excluded. — [FiltersManager.php (photos stable35)](https://raw.githubusercontent.com/nextcloud/photos/stable35/lib/Filters/FiltersManager.php)
- Memories features: sharing albums with users and groups and via public links, and collaborators can leave shared albums. — [Memories CHANGELOG](https://raw.githubusercontent.com/pulsejet/memories/master/CHANGELOG.md)

### Inferences
- Concrete DAV sequence for the tool, run as the album owner with an app password:
  1. `MKCOL /remote.php/dav/photos/alice/albums/Fotobuch-Vorschlag-2026`
  2. For each fileid: resolve the path (`files.by_id`), then `COPY /remote.php/dav/files/alice/<path>` with `Destination: /remote.php/dav/photos/alice/albums/Fotobuch-Vorschlag-2026/<basename>`.
  3. Optionally `PROPPATCH nc:collaborators` to share with a partner.

  This works with nc_py_api's DAV session adapter or plain `requests`/`httpx`.
- In the PHP context, `\OCP\Server::get(\OCA\Photos\Album\AlbumMapper::class)->create(...)`/`addFile(...)` works but uses a non-public Photos class that may change between Photos releases. The DAV path is the stable contract.
- A system tag is the lighter-weight "suggestion" vehicle: a single `assignTags` call, visible in Memories Tags and Files filters, global per file. An album is nicer for review in Memories (chronological grid, shareable). Doing both is cheap.

### Gaps
- No official developer-manual page for the Photos DAV album API was located; behaviour is taken from source and from Memories' client code.

---

## 6. Previews: storage in NC 32–35, reading 1024 px previews by file id from a sidecar

### Takeaway
NC 33 moved preview bookkeeping out of `oc_filecache` into new tables `oc_previews` (+ `oc_preview_locations`, `oc_preview_versions`). The on-disk layout for local storage is unchanged: `<datadir>/appdata_<instanceid>/preview/<7 hex chars of md5(fileid) as nested dirs>/<fileid>/<[version-]W-H[-crop][-max].ext>`. A sidecar with a read-only mount of the data dir can find a file's 1024 px preview from the file id alone (compute the path, or query `oc_previews`). This avoids HEIC/RAW decoding, which Nextcloud (and Memories' bundled VIPS since v11) already did.

### Cited Findings
- `OC\Preview\Db\Preview`, `PreviewMapper`, `Storage\LocalPreviewStorage`, `IPreviewStorage` and `StorageFactory` exist in stable33 and stable35 but not in stable31 or stable32. Those versions used `Preview\Storage\Root` (appdata folder via filecache). — e.g. [LocalPreviewStorage.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/Preview/Storage/LocalPreviewStorage.php); [Root.php stable31](https://raw.githubusercontent.com/nextcloud/server/stable31/lib/private/Preview/Storage/Root.php) (presence checked via HTTP 200/404 per branch)
- `LocalPreviewStorage::getPreviewRootFolder()` = `datadirectory + '/' + appdata dir name + '/preview/'`. `constructPath()` = root + `implode('/', str_split(substr(md5(fileId), 0, 7)))` + `/<fileId>/` + `$preview->getName()`. — [LocalPreviewStorage.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/Preview/Storage/LocalPreviewStorage.php)
- The legacy `Root::getInternalFolder($name)` used the same `md5`-7-chars nested layout. `LocalPreviewStorage::scan()`/`migratePreviews()` imports existing preview files into the DB (app config flag `previewMovedDone`) and moves old *flat* `preview/<fileId>/` folders to the nested layout. — [Root.php stable31](https://raw.githubusercontent.com/nextcloud/server/stable31/lib/private/Preview/Storage/Root.php); [LocalPreviewStorage.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/Preview/Storage/LocalPreviewStorage.php)
- Preview file name: `getName()` = `[<version>-]<width>-<height>[-crop][-max].<ext>`. `fromPath()` parses `(([A-Za-z0-9+/]+)-)?(\d+)-(\d+)(-crop)?(-max)?\.([a-z]{3,4})`. — [Preview.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/Preview/Db/Preview.php)
- Tables: `previews` (columns incl. `file_id`, `storage_id`, `old_file_id`, `location_id`, `width`, `height`, `mimetype_id`, `source_mimetype_id`, `mtime`, `size`, `max`, `cropped`, `encrypted`, `etag`, `version_id`), plus `preview_locations` and `preview_versions`. — [PreviewMapper.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/Preview/Db/PreviewMapper.php); [Preview.php](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/Preview/Db/Preview.php)
- With a primary object store, previews go to `ObjectStorePreviewStorage` instead of local files. — [StorageFactory.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/Preview/Storage/StorageFactory.php)
- previewgenerator 5.16.0-dev supports NC 33–35. Sizes are configured via `squareSizes`, `widthSizes`, `heightSizes`, `fillWidthHeightSizes`, `coverWidthHeightSizes`. "Preview sizes must be a power of 4", the minimum is 64, and the maximum is bounded by `preview_max_x/y`. — [previewgenerator info.xml](https://raw.githubusercontent.com/nextcloud/previewgenerator/master/appinfo/info.xml); [previewgenerator README](https://raw.githubusercontent.com/nextcloud/previewgenerator/master/README.md)
- Core occ `preview:generate <path|fileid> --size WxH` exists (stable32+). — [Preview/Generate.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/core/Command/Preview/Generate.php)
- HTTP fallback: `GET /index.php/core/preview?fileId=<id>&x=1024&y=1024&a=1`. — [PreviewController.php stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/core/Controller/PreviewController.php)
- Memories v11 bundles a VIPS decoder (HDR, ICC, AVIF, camera RAW), which "takes priority over Imagick/Imaginary". To refresh previews of existing photos, use "Refresh Metadata". — [Memories CHANGELOG](https://raw.githubusercontent.com/pulsejet/memories/master/CHANGELOG.md)

### Inferences
- Sidecar lookup for file id 123456: md5("123456") starts with `e10adc3` (computed), so the directory is `<datadir>/appdata_<instanceid>/preview/e/1/0/a/d/c/3/123456/`. List it and pick the file whose `max(W,H)` is 1024 (e.g. `1024-768.jpg`), or the `-max` file for full detail. To pick by SQL instead: `SELECT width, height, mimetype_id, max, cropped FROM oc_previews WHERE file_id = 123456`. `instanceid` comes from `config.php`.
- Requirements and caveats:
  - The sidecar needs read access to the files owned by the container's `www-data` uid, which under rootless Podman is a subuid. Mount `:ro` and use `--userns`/group mapping consistent with the Nextcloud container (`keep-id` or a matching `UserNS`/`GroupAdd` in the quadlet).
  - Server-side encryption (`encrypted` flag) or object storage would break direct reads.
  - Previews for files changed after generation may be stale. Compare `oc_previews.mtime`/`etag` with `oc_filecache.mtime`/`etag`.
- Previews are already orientation-corrected and colour-converted by the server's providers, which is convenient for CNN/CLIP input at 224–448 px. 1024 px is ample even for aesthetic/IQA models. This was not verified for every provider.

### Gaps
- Not verified whether NC 35 writes previews as JPEG or WebP by default, or which config key controls it. The extension is in the file name and `mimetype_id`, so the sidecar should just read whatever is there.
- No official admin-manual text about the NC 33 preview-table migration was found. The NC 33 upgrade page only mentions the MP3 cover provider being disabled by default ([upgrade_to_33](https://docs.nextcloud.com/server/stable/admin_manual/release_notes/upgrade_to_33.html)).

---

## 7. Permissions / multi-user: file ids across shares, who can tag/album what

### Takeaway
A file has one `fileid` regardless of how many users see it via shares. System tags are global per fileid, favorites are per (user, fileid), and albums are per user with each file's `owner` recorded. Server-side paths (PHP/occ/SQL) can act on any user. WebDAV with an app password acts only as that user. ExApps can act as any user via AppAPI auth.

### Cited Findings
- `oc_memories` has a unique index on `fileid` and no user column. The originally planned `uid` columns were removed. — [Version200000Date20220924015634](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Migration/Version200000Date20220924015634.php)
- System-tag assignment is keyed only by object id and type, with no user: `assignTags(string $objId, string $objectType, $tagIds)`. The table is `systemtag_object_mapping` (`objectid`, `objecttype`, `systemtagid`). `systemtag` has `name`, `visibility`, `editable`, `etag`, `color`. — [ISystemTagObjectMapper.php](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/public/SystemTag/ISystemTagObjectMapper.php); [SystemTagObjectMapper.php](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/SystemTag/SystemTagObjectMapper.php); [SystemTagManager.php](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/SystemTag/SystemTagManager.php)
- `occ tag:files:add` resolves a path or fileid and assigns regardless of user. Access levels are public/restricted/invisible. — [Command/Files/Add.php](https://raw.githubusercontent.com/nextcloud/server/stable35/apps/systemtags/lib/Command/Files/Add.php)
- Favorites are per user (`vcategory.uid`). `ITagManager::load(..., $userId)` works for any user ID server-side. `tagAs` for favorites resolves the node in *that user's* folder and fails if the user cannot see it. — [Tags.php](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/Tags.php); [TagManager.php](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/TagManager.php)
- Album entries store the file `owner` (`photos_albums_files.owner`). Memories looks up the owner of a file within an album and checks collaborators (users and groups) in `photos_albums_collabs`. — [AlbumMapper.php](https://raw.githubusercontent.com/nextcloud/photos/stable35/lib/Album/AlbumMapper.php); [Memories AlbumsQuery.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Db/AlbumsQuery.php)
- Photos filter albums search "the user's received-share mounts" but exclude files from shares with download disabled. — [FiltersManager.php](https://raw.githubusercontent.com/nextcloud/photos/stable35/lib/Filters/FiltersManager.php)
- ExApps authenticate with `userid:secret`, and AppAPI sets that user as active. nc_py_api's `NextcloudApp.set_user()` changes the acting user, and `users_list()` enumerates users. — [ExApp Authentication](https://docs.nextcloud.com/server/stable/developer_manual/exapp_development/tech_details/Authentication.html); [nc_py_api nextcloud.py](https://raw.githubusercontent.com/cloud-py-api/nc_py_api/main/nc_py_api/nextcloud.py)
- The REPORT filter for system tags uses `userFolder->searchBySystemTag(...)`, so results are limited to what the requesting user can see. — [FilesReportPlugin.php](https://raw.githubusercontent.com/nextcloud/server/stable35/apps/dav/lib/Connector/Sabre/FilesReportPlugin.php)

### Inferences
- For a household where photos live in one user's folder and are shared to a partner: one system-tag assignment is visible to both, as long as the tag is visible. Favorites must be read per user, so the labels could be the union of both users' favorites. An album belongs to one user and can be shared to the other as collaborator.
- In SQL, files reached through shares appear under the owner's storage (`home::<owner>`), and `oc_share`/`oc_mounts` map them to recipients. The tool can simply work on the owner's storage paths.
- An admin app password does not grant WebDAV access to other users' files. Cross-user writes therefore need PHP/occ (server side), per-user app passwords, or an ExApp.
- Use a "restricted" (visible, not user-assignable) tag such as `Fotobuch-Vorschlag-2026` so users see but cannot accidentally reuse it. Memories lists it because `visibility = 1`.

### Gaps
- Whether `occ tag:files:add` by *path* expects `/<user>/files/...` was not verified. `FileUtils::getNode` was not read; using the numeric file id avoids the question.

---

## 8. Conclusion: cheapest and most robust path for a single-admin rootless-Podman home server

### Takeaway
Use a hybrid. **Read** via read-only SQL (`oc_memories` + `oc_filecache` + `oc_vcategory*` + optionally `oc_recognize_face_*`) and read 1024 px previews directly from the data-dir mount (`oc_previews` / md5 path). **Write** through supported server-side APIs: one PHP script via `lib/base.php`, or `occ tag:files:add`, in the existing Recognize-worker-style container to set a restricted system tag. Create the review album via Photos DAV (MKCOL + COPY) with an app password, or skip the album and rely on the tag. The ExApp/AppAPI route is not worth it here: it needs HaRP plus Podman-socket exposure and a `/exapps/` proxy, is undocumented for rootless Podman, DSP is removed in NC 36, and it adds a lifecycle outside quadlets.

### Cited Findings
- Summary of the evidence behind the ranking:
  - HaRP/DSP need a Docker-API socket. Rootless sockets are "permitted with a warning", and DSP is removed in NC 36. — [HaRP README](https://raw.githubusercontent.com/nextcloud/HaRP/main/README.md)
  - Community reports of rootless-Podman HaRP deploy failures are unresolved (Aug 2026). — [NC forum](https://help.nextcloud.com/t/podman-harp-obsucrity/247908)
  - `tag:files:add` exists in NC ≥ 32. — [systemtags info.xml stable35](https://raw.githubusercontent.com/nextcloud/server/stable35/apps/systemtags/appinfo/info.xml)
  - Memories exposes date, size, EXIF and GPS per file in `oc_memories`. — [TimelineWrite.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Db/TimelineWrite.php)
  - Previews are addressable by fileid on disk and in `oc_previews`. — [LocalPreviewStorage.php](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/private/Preview/Storage/LocalPreviewStorage.php)
  - Memories shows visible system tags and Photos albums. — [TagsBackend.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/ClustersBackend/TagsBackend.php); [AlbumsQuery.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/Db/AlbumsQuery.php)

### Inferences
Comparison (effort for this use case, one admin, yearly batch, ~12k photos):

| Path | Read photos/dates | Read favorites | Write tags | Write album | Cross-user | Rootless-Podman fit | Effort / risk |
|---|---|---|---|---|---|---|---|
| A. SQL read-only + preview files (sidecar, ro mounts) | `oc_memories` (best: datetaken, w/h, exif, GPS) | `oc_vcategory*` join | no (SQL writes skip events) | no | yes (all users) | excellent (just mounts + DB creds) | ~1 day; risk: schema drift (Memories 2026 migrations, NC 33 preview tables) |
| B. PHP via `lib/base.php` (OCP) in Recognize-worker-like container | via IRootFolder / or SQL | `ITagManager->load(...,$uid)` | `ISystemTagObjectMapper::assignTags` (batch) | Photos `AlbumMapper` (internal API) | yes | excellent (already proven in this setup) | ~0.5–1 day; low risk for tags/favorites (public OCP), medium for AlbumMapper |
| C. occ (`tag:files:add <fileid> <tag> restricted`) | — | — | yes (per call, ~bootstrap cost) | no occ cmd | yes | excellent | hours; very low risk; slow-ish but fine for ≤500 files |
| D. WebDAV/OCS via nc_py_api (app password) | DAV SEARCH on `nc:metadata-photos-original_date_time` / PROPFIND | REPORT `oc:favorite` | `assign_tag` (PUT systemtags-relations) | raw DAV MKCOL/COPY on `/dav/photos/<uid>/albums/` | only per user with own app password | excellent (HTTP only) | ~1–2 days; most upgrade-stable; slow for 12k files over HTTP; originals/previews via HTTP |
| E. ExApp (AppAPI + HaRP, nc_py_api async) | WebDAV as any user (+ optional ro bind mount) | REPORT as any user | yes | DAV | yes (`set_user`) | poor–fair (socket exposure, containers outside quadlets, undocumented rootless) | several days + infra; ongoing AppAPI/HaRP churn |
| F. webhook_listeners | n/a (events only) | n/a | n/a | n/a | — | fine | only needed for incremental scoring; not for yearly batch |

- Recommended concrete pipeline:
  1. A Python sidecar in the pod mounts the data dir read-only and reads PostgreSQL with a read-only role. It pulls the year's photos plus labels (favorites in previous years' photos) plus Recognize tags/faces, and loads 1024 px previews from `appdata_*/preview/...` by fileid.
  2. It trains/scores and writes `fileid,score` to a shared volume.
  3. A tiny PHP script, run in the Recognize worker container (or `occ tag:files:add` in a loop), assigns the restricted tag `Fotobuch-Vorschlag-<Jahr>`. Optionally it also creates the album "Fotobuch <Jahr> – Vorschläge" via Photos DAV (MKCOL + COPY) with the user's app password.
  4. The user reviews in Memories (Tags or Albums view) and favorites the final picks. Those favorites become next year's labels.
  5. Cleanup next year with `occ tag:files:delete-all` or `occ tag:delete`.
- Guard against version drift: at start, read `oc_appconfig` `installed_version` for core, memories, photos and recognize, and abort if the major version is unknown. Prefer OCP/occ/DAV for all writes.

### Gaps
- No benchmarks were found for HTTP-based (WebDAV) bulk reads of ~12k previews versus direct file reads. The speed difference is inferred, not measured.
- The behaviour of Nextcloud's "Generated by AI" tag (`assignGeneratedByAITag`, since 34.0.0) was not investigated. It could be an alternative marker for machine suggestions. — [ISystemTagObjectMapper.php](https://raw.githubusercontent.com/nextcloud/server/stable35/lib/public/SystemTag/ISystemTagObjectMapper.php)
