# Recognize (nextcloud/recognize): internal architecture, and what it would cost to fork it for an aesthetic / photo-book score

Research date: 2026-12-12. The sources are the live `main` branch of github.com/nextcloud/recognize (CHANGELOG top entry 13.2.1, 2026-11-23; `main` is 14.0.0-dev), the app store listing, GitHub issues and PRs, and the Nextcloud server code and docs. All GitHub content was read through WebFetch of raw.githubusercontent.com or github.com pages. No clone was made. WebFetch summarises pages with a small model, so where a detail matters it is quoted in the words the fetch returned.

## 1. Architecture: how files are discovered and queued, how PHP runs Node.js, which backends and models are used, how tags are written, where faces are stored

### Takeaway
Recognize is a PHP Nextcloud app built as a pipeline:
1. A storage crawl job puts file IDs into one DB queue table per model (`recognize_queue_<model>`).
2. One `Classify<Model>Job` per storage/root takes batches from that queue.
3. The PHP `Classifier` base class starts `node src/classifier_<model>.js -` through Symfony Process. It sends file paths (1024 px JPEG previews) on stdin, one per line, and reads one JSON array of labels per line from stdout.
4. Results become collaborative system tags through `ISystemTagManager` and `ISystemTagObjectMapper`.

Inference runs in TensorFlow.js 4.x: `tfjs-node` natively, which needs AVX and glibc, or a WASM fallback. Faces are a special case. Their vectors go to the tables `recognize_face_detections` and `recognize_face_clusters`, and a separate clustering job groups them per user. Since v13.0.0 (2026-08-06) the classification can optionally be sent to a Python ExApp (`recognize_backend`) through TaskProcessing.

### Cited Findings
**App identity and platform**
- `appinfo/info.xml` on `main`: app id `recognize`, version `14.0.0-dev`, Nextcloud min 36 / max 36. Requirements are the Collaborative Tags app; native speed needs x86-64 with AVX and glibc; WASM mode runs on x86-64, arm64 or armv7l with glibc or musl; about 4 GB of free RAM is recommended. The only registered background job is `MaintenanceJob`. Commands: ResetFaces, ResetFaceClusters, ResetTags, ClearBackgroundJobs, RemoveLegacyTags, CleanupTags, Recrawl, DownloadModels, Classify, ClusterFaces. Repair steps: `InstallDeps` (install and post-migration) and `RemoveDuplicateFaceDetections` (live migration). Author: Marcel Klehr — [info.xml](https://raw.githubusercontent.com/nextcloud/recognize/main/appinfo/info.xml)
- Top-level `lib/` directories: AppInfo, AuditLog, BackgroundJobs, Classifiers, Clustering, Command, Controller, Dav, Db, Exception, Helper, Hooks, Migration, Public, Service, Settings, TaskProcessing, plus `Constants.php` — [lib listing](https://github.com/nextcloud/recognize/tree/main/lib)
- `src/` contents:
  - Node scripts: `classifier_faces.js`, `classifier_geo.js`, `classifier_imagenet.js`, `classifier_landmarks.js`, `classifier_movinet.js`, `classifier_musicnn.js`, `model-manager.js`
  - Label rules: `rules.yml`, `musicnn_rules.yml`, `things.json`/`things.js`
  - Backend self-tests: `test_libtensorflow.js`, `test_gputensorflow.js`, `test_wasmtensorflow.js`
  - Vue admin UI: `admin.js`, `main.js`, `components/`, `mixins/`
  - Model code directories: `efficientnet/`, `landmarks/`, `movinet/`, `musicnn/`

  — [src listing](https://github.com/nextcloud/recognize/tree/main/src)

**Discovery**
- `StorageCrawlJob` asks `StorageService::getFilesInMount($storageId, $overrideRoot, $models, $lastFileId, self::BATCH_SIZE)` for files in batches of `BATCH_SIZE = 2000`. It then re-schedules itself with argument `last_file_id`, which works as a cursor and replaces any "already processed" check. Routing:
  - images go to the imagenet queue and the faces queue (if those models are enabled);
  - landmarks are queued directly only if imagenet is off and the file already has a precondition tag;
  - videos go to movinet and audio files go to musicnn.

  — [StorageCrawlJob.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/BackgroundJobs/StorageCrawlJob.php)
- `StorageService` only crawls these mount types: `OC\Files\Mount\LocalHomeMountProvider`, `ObjectHomeMountProvider`, `OCA\Files_External\Config\ConfigAdapter` and `OCA\GroupFolders\Mount\MountProvider`. It queries `filecache` by path prefix and `fileid > lastFileId`. It filters by MIME type ID per media group (image/video/audio) and drops directories that contain an ignore marker for that group, and it orders by `fileid ASC` — [StorageService.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Service/StorageService.php)
- Ignore markers are `.noimage`, `.nomusic`, `.novideo` and `.nomedia` (the last one blocks all recognition) — [README](https://github.com/nextcloud/recognize)
- Filesystem events are also processed. Release 11.0.1 (2025-11-12) "Processes filesystem events asynchronously" and ignores trashbin events — [CHANGELOG](https://raw.githubusercontent.com/nextcloud/recognize/main/CHANGELOG.md)

**Queues and jobs**
- `QueueMapper::getQueueTable()` returns `'recognize_queue_'.$model`, so each model has its own table. Columns are `id`, `file_id`, `storage_id`, `root_id` and `update` (bool). The list of models is hard-coded in `QueueMapper::MODELS`: Imagenet, ClusteringFace, Landmarks, Movinet, Musicnn — [QueueMapper.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Db/QueueMapper.php)
- `QueueService::JOB_CLASSES` maps each `MODEL_NAME` to its job: Imagenet → `ClassifyImagenetJob`, ClusteringFace → `ClassifyFacesJob`, Landmarks → `ClassifyLandmarksJob`, Movinet → `ClassifyMovinetJob`, Musicnn → `ClassifyMusicnnJob`. `insertIntoQueue()` returns early unless app config `<model>.enabled` is `'true'`. `scheduleJob()` adds the job with arguments `storageId` and `rootId` if no matching job exists yet. `ClusterFacesJob`, `SchedulerJob` and `StorageCrawlJob` are handled separately — [QueueService.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Service/QueueService.php)
- Abstract `ClassifierJob`:
  - `setInterval(60)` and TIME_INSENSITIVE; parallel runs are allowed only if `concurrency.enabled` is `'true'`. Otherwise it returns when `anyOtherClassifierJobsRunning()` reports another classifier job.
  - If `<model>.enabled` is not `'true'` it removes itself. It calls `getFromQueue($model, $storageId, $rootId, $batchSize)` and sets up the filesystem as the first user who has a mount for that storage/root (`\OC_Util::setupFS`), then calls the abstract `classify(array $files)`.
  - Error handling: a `RuntimeException` means "retry later"; an `ErrorException` sets `<model>.status=false` and removes the job.
  - Subclasses implement `getBatchSize()` and `classify()`.

  — [ClassifierJob.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/BackgroundJobs/ClassifierJob.php)

**PHP → Node bridge (`lib/Classifiers/Classifier.php`)**
- The command is `[node_binary (app config), dirname(__DIR__,2).'/src/classifier_'.$model.'.js', '-']`, optionally prefixed with `nice_binary -<nice_value>`, and run with Symfony `Process`. No raw `proc_open` call appears in this file.
- Environment variables: `RECOGNIZE_GPU` (from `tensorflow.gpu`), `RECOGNIZE_PUREJS` (from `tensorflow.purejs`), `RECOGNIZE_CORES` (from `tensorflow.cores`). With cores set, the process is pinned with `taskset -cp`.
- stdin is `implode("\n", $paths)`. stdout is split on `\n`, and each line is `json_decode`d. Results are matched to inputs by position, and the method is a generator: `yield $processedFiles[$i] => $results`, after which the file is removed from the queue. If the number of results does not equal the number of paths, it throws `ErrorException('Classifier process error')`. Timeout = `count($paths) * $timeout`.
- Before inference, images are converted with the Nextcloud preview provider to `TEMP_FILE_DIMENSION = 1024`, with a GD fallback. JPEG quality comes from `recognize.preview.quality` (default 100). For imagenet, landmarks and faces, inputs over 8 MB or over 1024 px in either dimension are removed from the queue.

  — [Classifier.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Classifiers/Classifier.php)
- `ImagenetClassifier`:
  - `MODEL_NAME = 'imagenet'`; timeouts are 480 s per file natively and 600 s per file in pure-JS mode.
  - For each result it calls `$this->tagManager->assignTags($fileId, $results)` and sets `imagenet.status` and `imagenet.lastFile`.
  - When a label is in `LandmarksClassifier::PRECONDITION_TAGS`, it re-queues the file into the landmarks queue. Models are chained this way.

  — [ImagenetClassifier.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Classifiers/Images/ImagenetClassifier.php)

**Node side and TF.js backends**
- `classifier_imagenet.js` loads `@tensorflow/tfjs-node`, or `@tensorflow/tfjs-node-gpu` when `RECOGNIZE_GPU=true`. When `RECOGNIZE_PUREJS=true`, or if the native module fails to load, it uses `@tensorflow/tfjs` with `@tensorflow/tfjs-backend-wasm`, and `tf.setBackend(PUREJS ? 'wasm' : 'tensorflow')`.
  - Native mode runs EfficientNetV2 at 512 px; WASM mode runs EfficientNet-Lite4 at 380 px.
  - Models are loaded from `path.resolve(__dirname,'..','models',modelName)/model.json`. In WASM mode they are served over a local static HTTP server.
  - stdin is read with `get-stdin`. Inference uses topK 7 with softmax, then the per-class thresholds and categories in `rules.yml`.
  - Output is one `console.log(JSON.stringify(labels))` line per image, or `[]` on error.

  — [classifier_imagenet.js](https://raw.githubusercontent.com/nextcloud/recognize/main/src/classifier_imagenet.js)
- `package.json` (v13.2.1): engines Node 22.x and npm 11.x. Dependencies include `@tensorflow/tfjs`, `tfjs-backend-wasm`, `tfjs-node` and `tfjs-node-gpu` (all 4.x), `@vladmandic/face-api` ^1.7.11, `ffmpeg-static`, `jimp` ^0.22.10, `get-stdin`, `static-server`, `tar` and `yaml`. There is no onnxruntime and no sharp. Dev tooling: Vue 3.x, `@nextcloud/vue` 9.x and `@nextcloud/webpack-vue-config` 7.x — [package.json](https://raw.githubusercontent.com/nextcloud/recognize/main/package.json)
- Models used, with download sizes from the README:
  - objects: EfficientNetV2 (Google AutoML / TF Hub), about 1 GB
  - landmarks: Landmarks v1 model (TF Hub), about 300 MB
  - faces: face-api.js (no size given)
  - music genres: Musicnn, about 50 MB
  - video actions: MoViNet (TF Hub), about 50 MB

  Previews are written to /tmp; the README suggests a tmpfs mount for Docker — [README](https://github.com/nextcloud/recognize)

**Model download**
- `src/model-manager.js` downloads the whole repository tarball `https://github.com/nextcloud/recognize/archive/${ref}.tar.gz`, with `ref = process.env.GITHUB_REF || refs/tags/v${package.json version}`. It extracts only entries whose path contains `models`, into the app directory with `strip: 1`. The node scripts call `downloadAll()` when a model directory is missing — [model-manager.js](https://raw.githubusercontent.com/nextcloud/recognize/main/src/model-manager.js), [classifier_imagenet.js](https://raw.githubusercontent.com/nextcloud/recognize/main/src/classifier_imagenet.js)

**Runtime installation (`InstallDeps` repair step)**
- Node `v22.23.2` is downloaded from `https://nodejs.org/dist/`, with the musl fallback from `unofficial-builds.nodejs.org`, into `bin/node`.
- It runs the `tfjs-node` and `tfjs-node-gpu` install scripts (`cpu download` / `gpu download`) and the `ffmpeg-static` install script.
- It sets `tensorflow.purejs=true` on ARM, on musl, or when `/proc/cpuinfo` lacks `avx`.
- It sets `node_binary`, `nice_binary` and `ffmpeg_binary`, and passes Nextcloud proxy settings into these commands.
- It downloads no models.

  — [InstallDeps.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Migration/InstallDeps.php)

**Tags**
- `TagManager` uses `ISystemTagManager` (getTag/createTag/getAllTags/getTagsByIds/deleteTags) and `ISystemTagObjectMapper` (assignTags/unassignTags/getTagIdsForObjects/getObjectIdsForTags).
  - Label tags are created user-visible and user-assignable (`getTag($name, true, true)`).
  - A hidden marker tag, `RECOGNIZED_TAG = 'Tagged by recognize v3.0.0'`, is created with `false, false` and added to every classified file.
  - Names are normalised with `Util::sanitizeWordsAndEmojis()`, truncated to 64 bytes, and matched case-insensitively.
  - `assignTags()` merges the new tags with the file's existing tags and writes them with `objectMapper->assignTags((string)$fileId, 'files', ...)`.

  — [TagManager.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Service/TagManager.php)

**Faces**
- Migration `Version002002000Date20220614094721` creates two tables:
  - `recognize_face_detections`: `id`, `user_id`, `file_id`, `x`, `y`, `height`, `width`, `face_vector` (text), `cluster_id`
  - `recognize_face_clusters`: `id`, `title`, `user_id`

  — [migration](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Migration/Version002002000Date20220614094721.php)
- 10.0.1 (2025-08-29) renamed the MariaDB vector column to `face_vector`; 13.2.0 (2026-11-03) removed duplicate face detections and added "a global limit and per-user locks for clustering jobs" — [CHANGELOG](https://raw.githubusercontent.com/nextcloud/recognize/main/CHANGELOG.md)
- Memories reads these tables directly: `recognize_face_detections` (alias `rfd`) and `recognize_face_clusters` (`rfc`), joined to its own `memories` table. A code comment says "Starting with Recognize v3.6, the detections are duplicated for each user" — [Memories RecognizeBackend.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/ClustersBackend/RecognizeBackend.php)

**TaskProcessing / ExApp offload (new in 2026)**
- PR #1500, "feat: Wire up to use TaskProcessing if recognize_backend exApp is installed", by marcelklehr, was merged on 2026-08-06. It creates TaskProcessing task types and adds a settings switch for TaskProcessing mode, in which the batch size is a constant. It closes issue #73, which had been open since 2021 — [PR #1500](https://github.com/nextcloud/recognize/pull/1500), [Issue #73](https://github.com/nextcloud/recognize/issues/73)
- The task types are `AudioClassificationTaskType`, `ImageClassificationTaskType`, `ImageFaceRecognitionTaskType` and `VideoClassificationTaskType`, plus `TaskResultListener` — [TaskProcessing listing](https://github.com/nextcloud/recognize/tree/main/lib/TaskProcessing)
- `ImageClassificationTaskType`: ID `APP_ID . ':image:classification'`. Input `ListOfImages`; output `ListOfTexts`, where each text is a comma-separated list of categories — [ImageClassificationTaskType.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/TaskProcessing/ImageClassificationTaskType.php)
- `nextcloud/recognize_backend` is a Python ExApp deployed through AppAPI.
  - Models: ConvNeXt V2 Large (ImageNet-22k), InsightFace `buffalo_l` (SCRFD + ArcFace, 512-dim), VideoMAE Large (Kinetics-400) and Audio Spectrogram Transformer.
  - It runs on PyTorch 2.8.0+cu128 with an nvidia/cuda 12.8 base and falls back to CPU.
  - It polls `taskprocessing/next_task`.
  - The default models "can be swapped for compatible Hugging Face or InsightFace models through environment variables".
  - The repo page shows 31 commits and no releases.

  — [recognize_backend](https://github.com/nextcloud/recognize_backend)
- ExApps need AppAPI and a deploy daemon. HaRP is described as the newer, recommended daemon — [AppAPI admin docs](https://docs.nextcloud.com/server/stable/admin_manual/exapps_management/AppAPIAndExternalApps.html)

### Inferences
- The model list is hard-coded in at least four places: `QueueMapper::MODELS`, `QueueService::JOB_CLASSES`, the `StorageService` per-model MIME filters, and the `StorageCrawlJob` routing. A new model therefore needs edits across the existing pipeline; it is not a plug-in.
- The unit of work is always "one file → one JSON line → tags". The PHP side does not care what the Node script computes, as long as it prints one JSON value per input line in order.
- Inputs are already downscaled to 1024 px JPEG previews. That is plenty for typical aesthetic and IQA models (CLIP 224–336 px, NIMA 224 px). It is too small for pixel-level sharpness metrics at full resolution, but fine for coarse blur detection.
- In the user's setup (x86-64 with AVX, glibc Debian-based `nextcloud:35-fpm`), Recognize runs natively through `tfjs-node`, not WASM, unless the container hides AVX.

### Gaps
- `Constants.php` (exact `IMAGE_FORMATS` and `IGNORE_MARKERS_*` values), `ClusteringFaceClassifier`, `ClusterFacesJob`, the `lib/Clustering` algorithm and `AbstractTaskProcessingClassifier` were not read in full. The `MrdBallTree.php` mentioned in issue #1268 suggests an HDBSCAN-style clusterer, but that was not verified.
- It was not verified whether the `models/` directory is stored in Git LFS or as plain files, or how large the full repo tarball that `model-manager.js` downloads is.

## 2. What has to be added for a new classifier, whether it must be TF.js, and which aesthetic models exist in TF.js or ONNX

### Takeaway
A new predictor in a fork touches about 8–12 places in PHP, JS/Vue and migrations; section 3 gives the concrete list. Nothing in the PHP bridge requires TF.js. It spawns any `src/classifier_<model>.js` and only expects one JSON line per input. The Node script could just as well use `onnxruntime-node` or call out to Python. The best-known aesthetic models (LAION Aesthetic Predictor v2 on CLIP ViT-L/14, NIMA) are PyTorch/Keras originals. An ONNX version of the LAION MLP head and ONNX ports of CLIP (Xenova / transformers.js) exist publicly. No ready-made TF.js NIMA package was found.

### Cited Findings
- The bridge hard-codes only the script path pattern `src/classifier_'.$model.'.js` and the stdin/stdout protocol (one JSON line per input, same order). A result-count mismatch raises `ErrorException`. The Node binary path comes from app config `node_binary` — [Classifier.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Classifiers/Classifier.php)
- Existing classifiers chain through the queue. `ImagenetClassifier` inserts files into the landmarks queue when certain labels appear — [ImagenetClassifier.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Classifiers/Images/ImagenetClassifier.php)
- Queue tables are per model (`recognize_queue_<model>`) and must exist, so a new model needs a migration that creates its queue table — [QueueMapper.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Db/QueueMapper.php)
- Enablement is the app-config key `<model>.enabled` (checked in `QueueService::insertIntoQueue` and `ClassifierJob`). Status keys are `<model>.status` and `<model>.lastFile` — [QueueService.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Service/QueueService.php), [ClassifierJob.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/BackgroundJobs/ClassifierJob.php), [ImagenetClassifier.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Classifiers/Images/ImagenetClassifier.php)
- The admin UI is Vue 3 with nextcloud-vue 9 (since 13.0.0, 2026-08-06), built with webpack (`npm run build`) — [CHANGELOG](https://raw.githubusercontent.com/nextcloud/recognize/main/CHANGELOG.md), [package.json](https://raw.githubusercontent.com/nextcloud/recognize/main/package.json)
- There is no onnxruntime dependency today. The Node dependencies are TF.js 4.x, face-api, jimp, ffmpeg-static and others — [package.json](https://raw.githubusercontent.com/nextcloud/recognize/main/package.json)
- A 2024 collaborator comment found no newer TF.js image classification or detection models and suggested converting PyTorch models. That points to the TF.js model ecosystem as a bottleneck — [Issue #986](https://github.com/nextcloud/recognize/issues/986)
- LAION Aesthetics Predictor V2 is a linear/MLP head on OpenAI CLIP ViT-L/14 image embeddings — [NVIDIA NeMo Curator docs](https://docs.nvidia.com/nemo/curator/curate-images/process-data/filters/aesthetic.md), [pyiqa laion_aes_arch](https://iqa-pytorch.readthedocs.io/en/latest/_modules/pyiqa/archs/laion_aes_arch.html), [shunk031 aesthetics-predictor-v1-vit-large-patch14](https://huggingface.co/shunk031/aesthetics-predictor-v1-vit-large-patch14/blob/f7d7673c060f741079c76797b88e4b50d4458a2f/modeling_v1.py)
- An ONNX export of the LAION MLP head, `aesthetic_score_mlp.onnx`, is hosted in the Hugging Face Space `haor/clip_aes_onnx`. Its app.py runs it with ONNX Runtime and gets embeddings from CLIP ViT-L/14 in Python. Last commit was around April 2024 — [HF Space app.py](https://www.huggingface.co/spaces/haor/clip_aes_onnx/blob/main/app.py), [ONNX file history](https://huggingface.co/spaces/haor/clip_aes_onnx/commits/main/aesthetic_score_mlp.onnx)
- The head expects the 768-dim projected ViT-L/14 `image_embeds`; using the wrong CLIP variant produces errors — [ComfyUI AestheticScore node](https://comfy.icu/node/AestheticScore)
- ONNX ports of CLIP for transformers.js exist: `Xenova/clip-vit-large-patch14`, `Xenova/clip-vit-base-patch16/32` and MobileCLIP (`Xenova/mobileclip_b`). The model cards document `CLIPVisionModelWithProjection` for image embeddings, and newer cards reference `@huggingface/transformers` — [Xenova/clip-vit-large-patch14](https://huggingface.co/Xenova/clip-vit-large-patch14), [Xenova/clip-vit-base-patch16](https://huggingface.co:443/Xenova/clip-vit-base-patch16), [Xenova/clip-vit-base-patch32](https://huggingface.co/Xenova/clip-vit-base-patch32), [Xenova/mobileclip_b](https://huggingface.co/Xenova/mobileclip_b)
- A Node.js server-side example for running OpenAI CLIP ONNX models exists. It notes that the float32 files are about 4x larger than necessary — [openai-clip-js](https://github.com/josephrocca/openai-clip-js)
- NIMA (Google, 2017) is a no-reference aesthetic/technical quality model. Implementations are Keras, TensorFlow or PyTorch (idealo, titu1994, yunxiaoshi), plus a LiteRT re-authoring on Hugging Face. A food-photo NIMA project lists a TF.js web version only as a to-do. No ready-made TF.js NIMA was found — [Google Research blog](https://research.google/blog/introducing-nima-neural-image-assessment/), [titu1994 NIMA](https://awesome.ecosyste.ms/projects/github.com%2Ftitu1994%2Fneural-image-assessment), [yunxiaoshi NIMA](https://github.com/yunxiaoshi/neural-image-assessment), [NIMA-LiteRT](https://huggingface.co/litert-community/NIMA-LiteRT), [Food NIMA](https://github.com/masterTW/Tensorflow_NIMA_Food_Photo_Aesthetic_Evaluation)
- The Python `recognize_backend` ExApp already runs PyTorch and Hugging Face models and lets admins swap models through environment variables. Its contract, however, is Recognize's fixed TaskProcessing types; image classification returns comma-separated category text — [recognize_backend](https://github.com/nextcloud/recognize_backend), [ImageClassificationTaskType.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/TaskProcessing/ImageClassificationTaskType.php)

### Inferences
- **Not limited to TF.js.** A `src/classifier_aesthetic.js` could use `onnxruntime-node` (CLIP ViT-L/14 vision encoder + LAION MLP head) or `@huggingface/transformers`. It could also `execa` a Python script, and `execa` is already a dependency. The PHP side would not notice the difference. The costs are in packaging (native onnxruntime binaries in `node_modules`, an extra dependency tree) and in the `remove-binaries`/`InstallDeps` logic, which today only knows about tfjs and ffmpeg.
- **Cheapest model stack under CPU-only and 3 GB RAM.** CLIP ViT-L/14 image encoder (ONNX, ideally int8/fp16-quantised) plus the LAION MLP head, both from existing public ONNX files. The CLIP embedding (768-dim) can also be stored and reused for personalisation: a logistic regression on the user's favourites. One forward pass then serves both a generic aesthetic score and a personal score. Smaller alternatives are MobileCLIP and ViT-B/16; the LAION head, however, is trained for ViT-L/14 embeddings only.
- **Runtime.** It was not measured in this research. As a rough guess, ViT-L/14 at about 1–2 s per image on 3 CPU cores puts 10k images at roughly 3–6 hours, acceptable once a year. This needs benchmarking.
- **ExApp route.** Pointing `recognize_backend`'s image-classification model at an HF "aesthetic classifier" through environment variables would replace the object tagging and only yield text labels. It also needs AppAPI plus a deploy daemon, which is awkward in rootless Podman. It does not deliver a numeric score.

### Gaps
- No benchmark of onnxruntime-node CLIP ViT-L/14 on CPU was found. Memory and latency figures above are guesses.
- It was not confirmed whether transformers.js in Node uses `onnxruntime-node` under the hood, or whether a maintained TF.js conversion of a CLIP + aesthetic head exists.
- The licences of the LAION head and of the AVA-trained NIMA weights were not checked. AVA is a scraped dataset, which matters for Recognize's "Ethical AI" rating.

## 3. Is Recognize purely per-file? Could it express group-level or relative decisions, and what would have to change?

### Takeaway
The classification pipeline is strictly per file. Each file is queued, classified in isolation and tagged, and the hidden marker tag means "done". Results are stored only as tags; there is no score or embedding storage for objects. The one group-level component is face clustering: face vectors are stored in `recognize_face_detections` and a separate per-user clustering job writes clusters. That is the template for any relative or per-year logic. Best-of-burst, ranking within a year, personalised models trained on favourites and diversity constraints all need new storage (scores/embeddings tables), a new per-user or per-year job, and an output channel (tags or an album). None of these exist for non-face models.

### Cited Findings
- `Classifier::classifyFiles()` yields `QueueFile => results` per file and removes each file from the queue after processing. Results are matched by input position only — [Classifier.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Classifiers/Classifier.php)
- `TagManager::assignTags()` writes labels plus the hidden `Tagged by recognize v3.0.0` tag for every classified file. Tags have no numeric value field: system tags are name-only, and names are truncated to 64 bytes — [TagManager.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Service/TagManager.php)
- Face vectors and cluster IDs are persisted per user (`recognize_face_detections.face_vector`, `cluster_id`, `user_id`; `recognize_face_clusters`) — [migration](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Migration/Version002002000Date20220614094721.php)
- Clustering is a separate step. 13.2.0 added "a global limit and per-user locks for clustering jobs"; 13.1.0 adjusts the clustering batch size to the memory limit — [CHANGELOG](https://raw.githubusercontent.com/nextcloud/recognize/main/CHANGELOG.md)
- The crawl runs per storage/root, not per user. `ClassifierJob` sets up the filesystem as the first user who has a mount for that storage — [ClassifierJob.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/BackgroundJobs/ClassifierJob.php)
- Face detections are duplicated per user who can see a file (Memories comment). Issue #1588 (opened 2026-10-27) requests storing each face detection once per file, because group-folder detections are copied to every user — [Memories RecognizeBackend.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/ClustersBackend/RecognizeBackend.php), [issue search](https://github.com/nextcloud/recognize/issues?q=is%3Aissue+aesthetic+OR+quality+OR+blur+OR+duplicate+OR+CLIP+OR+embeddings)
- Open issue #945 (2023) asks for clusters of unassigned faces with a variable "similarity score". It is the nearest thing in the tracker to "similarity" features — [issue search](https://github.com/nextcloud/recognize/issues?q=is%3Aissue%20similar%20OR%20semantic%20OR%20aesthetic%20OR%20blurry%20OR%20%22best%20photos%22)

### Inferences
**Per-file score, the minimal fit with Recognize.** Each step below copies an existing pattern:
1. **Node script.** `src/classifier_aesthetic.js` prints e.g. `{"score":5.8,"embedding":[...]}` or just a bucket list.
2. **Classifier class.** `lib/Classifiers/Images/AestheticClassifier.php` (`MODEL_NAME='aesthetic'`) calls `classifyFiles()` and either maps the score to bucket tags (for example "Ästhetik ★★★★") with `TagManager::assignTags`, or writes into a new table `recognize_aesthetic_scores(file_id, user_id?, score, embedding, model_version)`.
3. **Job class.** `lib/BackgroundJobs/ClassifyAestheticJob.php` extends `ClassifierJob` and implements `getBatchSize()` and `classify()`.
4. **Model registration.** Add the model to `QueueMapper::MODELS`, `QueueService::JOB_CLASSES`, the `StorageService` image-model filter, `StorageCrawlJob` routing and `anyOtherClassifierJobsRunning()`. A simpler option is to chain it from `ImagenetClassifier`, the way landmarks are chained.
5. **Migrations.** One creates `recognize_queue_aesthetic`; another creates the score/embedding table.
6. **Settings.** Add the keys `aesthetic.enabled`, `aesthetic.batchSize`, `aesthetic.status` and `aesthetic.lastFile`, a toggle in the Vue admin component, and the matching `AdminSettings`/`SettingsController` initial-state plumbing.
7. **Housekeeping.** Add the model to the reset/cleanup commands and the model download (`models/aesthetic/...`).
8. **Deployment.** In the user's Ansible quadlet, add `ClassifyAestheticJob` to the `occ background-job:worker` job list.

**Group-level and per-year selection.** This needs a new `SelectPhotobookJob` (per user, per year; modelled on `ClusterFacesJob`) or an occ command `recognize:photobook --user X --year 2026`. It would:
- read the stored scores and embeddings for the user's files taken in that year (capture date from Memories' table or EXIF);
- read the user's favourites as positive labels;
- train a small per-user model (logistic regression or kNN on CLIP embeddings);
- suppress near-duplicates and bursts (cosine similarity between embeddings, time windows);
- enforce diversity (per month/event quotas);
- write a tag such as "Fotobuch-Kandidat 2026".

None of this exists in Recognize. Only the face-clustering code shows how to iterate vectors per user. A once-a-year selection also fits poorly with Recognize's always-on incremental queue model; an occ command is more natural.

**Favourites access.** Nextcloud favourites are per-user tags, separate from system tags (the legacy `ITagManager`/"files" category). Recognize does not touch them today, so reading them would be new code. This was not verified in this research.

**Per-user scores.** Shared and group-folder files are seen by several users, so a per-user score has to be keyed by `(user_id, file_id)`. That repeats the face-duplication design question raised in #1588.

### Gaps
- The `ClusterFacesJob` / `lib/Clustering` code was not read, so it is unclear how reusable its per-user iteration is.
- The best source for capture date in a Recognize fork (Memories' `memories` table vs EXIF parsing in Node) was not examined.

## 4. Maintenance status: releases 2025–2026, Nextcloud 33/34/35 compatibility, maintainers, activity, feature requests on aesthetic/quality/CLIP

### Takeaway
Recognize is actively released, with one major per Nextcloud major: 10.0 (NC32, July 2025), 11.0 (NC33, Nov 2025), 12.0 (NC34, Apr 2026), 13.0 (NC35, Aug 2026). The latest is 13.2.1 (2026-11-23), listed in the app store for NC35. `main` is already 14.0.0-dev for NC36. The README states, however, that the app is "currently maintained with **limited effort**". The effective maintainer is Marcel Klehr (Nextcloud), and co-maintainers are being sought. The tracker has no visible request or maintainer statement on aesthetic or quality scoring, blur, CLIP or semantic search. The 2024–2026 development focus was faces, robustness and the 2026 ExApp backend; no new classifier was added in that period.

### Cited Findings
**Release history from the CHANGELOG, with dates** — [CHANGELOG](https://raw.githubusercontent.com/nextcloud/recognize/main/CHANGELOG.md)
- 9.0.2 (2025-07-07): warning when systemtags is disabled; movinet + WASM fix. 9.0.3 (2025-07-07): build fix.
- 10.0.0 (2025-07-07): drops NC31, adds NC32. 10.0.1–10.0.4 (2025-08-29 to 2025-09-01): `face_vector` column rename and migration fixes.
- 11.0.0 (2025-11-12): drops NC32 ("the 10.x branch remains maintained until 32 reaches end-of-life"), adds NC33. 11.0.1 (2025-11-12): async filesystem events, ffmpeg autodetection.
- 12.0.0 (2026-04-07): drops NC33, lazy-config migration, `getById` replacement, TIFF no longer classified.
- 13.0.0 (2026-08-06): drops NC<35, adds NC35, `recognize_backend` ExApp integration, Vue 3 / nextcloud-vue 9, HTTP proxy env vars passed to Node.
- 13.1.0 (2026-08-26): "Adds Nextcloud 36 support", Node v22, automatic clustering batch size, admin page fix.
- 13.2.0 (2026-11-03): bulk loading of DAV detections, near-duplicate face removal, clustering limits and locks, logging of model download URLs, google-img-scrap removed.
- 13.2.1 (2026-11-23): face-dimension mismatch warning, smaller TaskProcessing batch size, audit logging.

**App store and repository state**
- App store as of Dec 2026: the latest stable is 13.2.1 for NC35, and the page shows no version for NC36. Maintenance lines: 12.0.3 (NC34), 11.0.1 (NC33), 10.0.7 (NC32), 9.0.9 (NC31), 8.2.2 (NC30). Author/owner: Marcel Klehr. Rating "Neutral". Last updated about 2.5 weeks before the fetch — [App store](https://apps.nextcloud.com/apps/recognize)
- This partly contradicts the CHANGELOG claim that 13.1.0 adds NC36 support. `main`'s info.xml is 14.0.0-dev with min = max = 36 — [CHANGELOG](https://raw.githubusercontent.com/nextcloud/recognize/main/CHANGELOG.md), [info.xml](https://raw.githubusercontent.com/nextcloud/recognize/main/appinfo/info.xml)
- README: "currently maintained with **limited effort**". The maintainers fix critical bugs and merge community PRs for new features and fixes, and they are looking for co-maintainers. Repo stats at fetch time: 701 stars, 77 forks, 96 open issues, 72 PRs, 2,506 commits — [README](https://github.com/nextcloud/recognize)
- Other people active in 2026: szaimen pushed commit dfef072, "feat: Add ExApp classification backend (dedicated devices)", on 2026-06-09. A community member (lord0gnome) offered to work on remote processing in February 2026 — [Issue #73](https://github.com/nextcloud/recognize/issues/73)

**Feature-request search**
- Searches for aesthetic, quality, blur, duplicate, CLIP, embeddings, similar, semantic and "best photos" turned up no issue about aesthetic or quality scoring, blur detection, CLIP or semantic search; `is:issue CLIP` returned 0 results.
- The matches were face-related ones such as #1603/#1604/#1588 (near-duplicate face detections, Nov 2026) and others:
  - #1615 (opened 2026-11-20): use each user's Memories timeline folders as the scan scope.
  - #1085 (open, Jan 2024): move to better face models.
  - #945 (open, 2023): similarity-score clusters.
  - #1434 (closed Jan 2026): tagging of TikTok-like content.

  — [search 1](https://github.com/nextcloud/recognize/issues?q=is%3Aissue+aesthetic+OR+quality+OR+blur+OR+duplicate+OR+CLIP+OR+embeddings), [search 2](https://github.com/nextcloud/recognize/issues?q=is%3Aissue%20similar%20OR%20semantic%20OR%20aesthetic%20OR%20blurry%20OR%20%22best%20photos%22), [search 3](https://github.com/nextcloud/recognize/issues?q=is%3Aissue%20CLIP)
- A web search likewise found no Recognize issue requesting duplicate detection or semantic search. Related older requests: #986 (modern models), #1083 (screenshot detection, Jan 2024, title only from a search snippet) and #1062 (external taggers) — [WebSearch results incl. issue #986](https://www.github.com/nextcloud/recognize/issues/986)

### Inferences
- Compatibility pattern: each Nextcloud major has needed a new Recognize major that drops the previous NC version, with breaking internals: lazy app config (12.0), Vue 2 → 3 (13.0), DB vector-column changes (10.0.1). A fork therefore has to be rebased at least twice a year, at every NC major, and some rebases touch the admin UI and the DB layer.
- The user's NC35 needs Recognize 13.x; 12.x is the last line for NC34.

### Gaps
- Exact release dates for 12.0.1–12.0.3, 10.0.5–10.0.7 and 9.0.4–9.0.9 were not obtained. They appear in the app store but not in `main`'s CHANGELOG, presumably because they live on stable branches.
- GitHub issue search through WebFetch may be incomplete: discussions were not searched, and the OR syntax may not be honoured. Forum threads about Recognize and aesthetics were not searched.

## 5. Fork cost: app id, build tooling, signing and integrity, Nextcloud upgrades, model hosting

### Takeaway
A fork that keeps the app id `recognize` replaces upstream: only one app per id can be installed. It must also be protected from app-store "updates", and Memories' face integration keeps working only if the fork keeps the `recognize_face_*` tables. Running a fork alongside upstream requires a deep rename (namespace, table prefixes, occ command names, config keys, marker tag, JS bundle names, model-download URL).

Self-built apps without `appinfo/signature.json` are skipped by Nextcloud's integrity checker. Signing would need a certificate issued by Nextcloud and is not required for private use.

The build uses `make` with composer, npm and webpack, and Node 22. The runtime downloads Node, the tfjs native binaries and models from the internet unless this is changed. Models are fetched as the GitHub tarball of `refs/tags/v<version>`, so a fork must either host its own tagged tarball or patch `model-manager.js`.

### Cited Findings
**Build and packaging**
- Makefile (version 13.2.1):
  - `dev-setup` = clean + `npm ci` + `composer install` + `install-binaries`; `all` = dev-setup + `npm run build`.
  - `appstore` rsyncs CHANGELOG, README, templates, node_modules, package/composer files, src, js, lib, l10n, img, appinfo, bin and vendor into `build/artifacts/recognize-<ver>.tar.gz`.
  - `release` = `remove-devdeps` + `remove-binaries` (deletes the tfjs-node, tfjs-node-gpu and ffmpeg-static binaries so they are re-downloaded for the target platform) + `appstore`.
  - Signing: only `openssl dgst -sha512 -sign` of the tarball with `~/.nextcloud/certificates/recognize.key`, printed as base64. There is no `occ integrity:sign-app`.

  — [Makefile](https://raw.githubusercontent.com/nextcloud/recognize/main/Makefile)
- README manual installation: clone into the apps directory and run `make`. Dependencies are make, git, Node.js with npm (the README still says v16.x, stale versus package.json's Node 22), PHP 8.0+ and Composer — [README](https://github.com/nextcloud/recognize), [package.json](https://raw.githubusercontent.com/nextcloud/recognize/main/package.json)

**Runtime downloads**
- At install, `InstallDeps` downloads Node v22.23.2 from nodejs.org and runs the tfjs-node "download" install scripts. It honours the Nextcloud proxy configuration — [InstallDeps.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Migration/InstallDeps.php)
- Models come from `https://github.com/nextcloud/recognize/archive/${ref}.tar.gz` with `ref = GITHUB_REF || refs/tags/v${package.json version}` — [model-manager.js](https://raw.githubusercontent.com/nextcloud/recognize/main/src/model-manager.js)

**Integrity checking and signing**
- Nextcloud server `Checker::runInstanceVerification()` checks an app only if it is shipped, or else only if `appinfo/signature.json` exists. Apps meeting neither condition are skipped. `isCodeCheckEnforced()` is false on the `''` and `git` channels and otherwise follows `integrity.check.disabled` — [Checker.php](https://raw.githubusercontent.com/nextcloud/server/master/lib/private/IntegrityCheck/Checker.php)
- Nextcloud docs on signing:
  - Code signing is "required for all applications on apps.nextcloud.com" and optional for non-Featured apps.
  - Certificates must be issued by the Nextcloud Root Authority, through a CSR submitted as a PR to the app-certificate-requests repo, and the CN must match the app id.
  - Changes after signing produce `INVALID_HASH`, `EXTRA_FILE` or `MISSING_FILE`.
  - Integrity errors show a warning on the admin page but do not stop Nextcloud.

  — [Code signing docs](https://docs.nextcloud.com/server/latest/developer_manual/app_publishing_maintenance/code_signing.html)

**Coupling with Memories**
- Memories reads `recognize_face_detections` and `recognize_face_clusters` directly. Whether Recognize is enabled is decided in `SystemConfig::recognizeIsEnabled()`, which was not read — [Memories RecognizeBackend.php](https://raw.githubusercontent.com/pulsejet/memories/master/lib/ClustersBackend/RecognizeBackend.php)

### Inferences
**Two fork strategies**
- (a) *Same app id `recognize`, version-bumped fork.* This is the simplest code-wise; Memories faces keep working and the existing data is reused.
  - Risks: the app store/updater may offer or install upstream versions over it. Mitigations are to pin the app (exclude it from `occ app:update --all`), use a version string above upstream, or install from a custom apps path the updater does not touch; the exact updater behaviour was not verified.
  - If the fork tree contains a `signature.json` from an upstream tarball, it must be deleted, or every changed file shows up as an integrity error.
- (b) *Renamed app id (e.g. `recognize_photobook`) running alongside upstream.* Every collision point must be renamed: the `OCA\Recognize` namespace and `Application::APP_ID`, the `recognize_*` DB tables (both apps would otherwise create the same tables), the occ commands `recognize:*`, the app-config keys, the `Tagged by recognize v3.0.0` marker tag (a shared system-tag namespace), JS bundle names, routes and l10n, and the model-download URL.
  - That is essentially the whole codebase. At that point a **new minimal app** that copies only `Classifier.php`, `ClassifierJob`, the queue and crawl services and one Node script would be smaller and easier to maintain than a renamed fork.

**Build for the user's stack.** Use a multi-stage build in the custom `nextcloud:35-fpm` image: a Node 22 + composer stage runs `make` and `npm run build`, and the result is copied into `custom_apps/`.
- Point `node_binary` at the image's own Node to avoid the nodejs.org download in `InstallDeps`.
- Pre-bake the models into the image or a volume, so that `model-manager.js` never fetches GitHub tarballs.
- The rootless Podman worker container needs `tmp` space for the 1024 px previews. The README recommends tmpfs.

**Model hosting.** The cheapest option is to ship the ONNX files in the image or a mounted volume (CLIP ViT-L/14 ≈ 1 GB+ in fp32) and remove the download step. Publishing a fork with a release tarball on GitHub would also work with `model-manager.js` by setting `GITHUB_REF` or editing the URL.

**Ongoing maintenance.** The fork has to be rebased on each upstream major, about twice a year at the NC majors in spring and late summer/autumn. Expect conflicts in the hard-coded model lists, the Vue admin page and the migrations. With the "limited effort" maintenance status, upstream fixes arrive at a moderate pace (2–4 releases per half-year in 2025–2026), so a long-lived fork is moderately but not extremely costly to keep current.

### Gaps
- Whether Recognize's app-store tarballs contain an `appinfo/signature.json` was not verified. The Makefile shows no `occ integrity:sign-app`, which suggests not, but the app-store pipeline may differ.
- Exact behaviour of Nextcloud's app updater for a locally modified app with the same id and a higher version was not verified.
- How Memories' `SystemConfig::recognizeIsEnabled()` detects Recognize (app id and minimum version) was not read, so it is unconfirmed whether a renamed fork could feed Memories' face view.

## 6. Upstream contribution: guidelines, previous external classifiers, and whether a non-tag "score" fits the app's scope

### Takeaway
Upstream says it accepts community feature PRs and seeks co-maintainers. In 2024 the maintainer said Nextcloud GmbH is unlikely to invest in new models himself but would guide contributors. No new classifier has been added by anyone in 2024–2026; the five model families are unchanged. The big 2026 change, the ExApp backend, was done by Nextcloud staff. The app's stated scope is "tags for photos and music", and there are no requests for aesthetic or quality scores. A tag-bucketed "aesthetic" classifier might be accepted. A personalised, favourites-trained, per-year "photo-book" selector is clearly outside the current scope and would also have to cover the TaskProcessing/ExApp path to fit the 2026 architecture.

### Cited Findings
- README: contributors should announce their work in the relevant issue, make sure tests pass, and contact the maintainers by email or through an issue. The maintainers merge community PRs for features and fixes and are looking for co-maintainers; the app is maintained "with limited effort" — [README](https://github.com/nextcloud/recognize)
- On 2024-05-08 marcelklehr wrote that "Nextcloud GmbH is unlikely to spend efforts on revamping the models, sadly". He offered guidance to contributors and pointed to #73 as a starting task. The issue (modern models, e.g. RAM, Florence-2) is still open and in Backlog — [Issue #986](https://github.com/nextcloud/recognize/issues/986)
- Issue #1062, "Support for external taggers" (2023), got no explicit maintainer answer and was moved from "In progress" to "Backlog" on 2025-12-03 — [Issue #1062](https://github.com/nextcloud/recognize/issues/1062)
- Issue #73 (remote/GPU processing): community contributors tried and gave up (2025); a community offer came in February 2026. The feature was then delivered by maintainers (marcelklehr's PR #1500, szaimen's commit) in June–August 2026 — [Issue #73](https://github.com/nextcloud/recognize/issues/73), [PR #1500](https://github.com/nextcloud/recognize/pull/1500)
- The 2024–2026 CHANGELOG lists no new classifiers or model changes on the TF.js side. The new models (ConvNeXt V2, buffalo_l, VideoMAE, AST) arrived only via the separate Python `recognize_backend` ExApp — [CHANGELOG](https://raw.githubusercontent.com/nextcloud/recognize/main/CHANGELOG.md), [recognize_backend](https://github.com/nextcloud/recognize_backend)
- App description: it "adds tags to photos and music using on-premises machine learning", with tags stored as Collaborative Tags — [info.xml](https://raw.githubusercontent.com/nextcloud/recognize/main/appinfo/info.xml)
- Recognize publishes "Ethical AI" ratings per feature; music genre recognition is rated yellow because its training data is not freely available — [README](https://github.com/nextcloud/recognize)

### Inferences
**Requirements for an upstream PR**
- Upstream now has two backends: Node/TF.js locally and Python via TaskProcessing/ExApp. A new upstream classifier would probably be expected to work in both, or at least not break TaskProcessing mode, which roughly doubles the work. It would also need a new TaskProcessing task type, or a reuse of `image:classification` with bucket labels.
- An AVA- or LAION-trained aesthetic model would probably get a yellow or red Ethical-AI rating, because the training data is scraped or not freely licensed. That makes acceptance less certain.

**What fits upstream's scope**
- A score could be mapped to tags ("Ästhetik: hoch/mittel/niedrig") and stay within the tag-based scope.
- Per-user favourites training and per-year selection do not fit a generic tagging app; they are a product feature more akin to Memories.

**Timeline**
- Review latency would be slow ("limited effort"), so the contribution would not help for this year's (2026) photo book. It could be worth it for the long run only for the generic aesthetic-tag part.

### Gaps
- `CONTRIBUTING.md` was not found or read. Only the README contribution section was used.
- No record was found of any external contributor adding a full classifier. The landmarks, movinet and musicnn history (around 2021–2022) was not checked for authorship.

## 7. Rough effort estimate, and whether a fork is the cheapest path

### Takeaway
These are estimates for an experienced PHP/JS developer who knows Nextcloud a little, not cited facts.
- **Fork plus one per-file aesthetic score as tag buckets:** about 1.5–3 weeks to working and deployed, plus about 1–3 days per Nextcloud major for rebasing (about twice a year).
- **Adding a per-user, favourites-trained per-year selection** with burst and duplicate suppression and diversity: about 2–4 more weeks.

Because the selection runs once a year and is batch-oriented, a fork of Recognize is probably *not* the cheapest path. A standalone script or container, or a minimal custom app, can reuse the same models (CLIP + LAION head, logistic regression on favourites) without inheriting Recognize's queue machinery, rename problems and upgrade treadmill.

### Cited Findings (inputs to the estimate)
- A new model touches the hard-coded lists in `QueueMapper::MODELS`, `QueueService::JOB_CLASSES`, `StorageService` and `StorageCrawlJob` — [QueueMapper.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Db/QueueMapper.php), [QueueService.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Service/QueueService.php), [StorageService.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/Service/StorageService.php), [StorageCrawlJob.php](https://raw.githubusercontent.com/nextcloud/recognize/main/lib/BackgroundJobs/StorageCrawlJob.php)
- The Node side today has no ONNX support, so a new runtime dependency must be added and packaged — [package.json](https://raw.githubusercontent.com/nextcloud/recognize/main/package.json), [Makefile](https://raw.githubusercontent.com/nextcloud/recognize/main/Makefile)
- Public ONNX building blocks exist: the LAION MLP head (`aesthetic_score_mlp.onnx`) and Xenova CLIP ONNX ports — [HF Space](https://www.huggingface.co/spaces/haor/clip_aes_onnx/blob/main/app.py), [Xenova/clip-vit-large-patch14](https://huggingface.co/Xenova/clip-vit-large-patch14)
- Upstream breaking changes per NC major in 2025–2026: lazy config, Vue 3, DB column changes, NC-version drops — [CHANGELOG](https://raw.githubusercontent.com/nextcloud/recognize/main/CHANGELOG.md)

### Inferences (estimates, not sourced)
**A. Fork + per-file aesthetic score (tags only).** About 7–15 working days.
- Node script with onnxruntime-node, CLIP preprocessing and LAION head, verified against the Python reference: 2–4 days.
- PHP classifier and job class, registration in the model lists, migration for the queue table, settings keys: 2–3 days.
- Vue admin toggle and build: 0.5–1 day.
- Model packaging and hosting, image build in Ansible, worker-quadlet job list: 1–3 days.
- Test run on about 10k photos on 3 CPUs, threshold and bucket tuning: 1–3 days.

**B. Plus a score/embedding table and per-year selection.** About 10–20 additional working days.
- Migration for `(user_id, file_id, score, embedding)`: 1 day.
- Reading favourites and capture dates: 1–2 days.
- Per-user training (logistic regression or kNN on 768-dim embeddings, in PHP or Node): 2–4 days.
- Burst and near-duplicate suppression, time and event diversity, quota of 200–500: 3–6 days.
- Output as tag "Fotobuch-Kandidat <Jahr>" visible in Memories, and an occ command `--user --year`: 1–2 days.
- Evaluation against past photo books (held-out favourites) and iteration: 2–5 days.

**C. Ongoing.** About 1–3 days per NC major rebase (two a year), plus occasional dependency breakage (tfjs, onnxruntime, Node majors).

**Comparison**
- *Upstream contribution* of the generic aesthetic-tag part costs about A plus 30–100% (both backends, tests, review rounds, Ethical-AI discussion) with uncertain acceptance and timing. The personalised per-year part would almost certainly stay private.
- *Cheaper alternatives:*
  - (1) An external batch script or container, run once a year: it reads photos and favourites and writes a system tag via WebDAV/OCS (or occ). No Nextcloud-app packaging, signing or rebasing, and it can use Python, PyTorch or ONNX directly. Probably 1–2 weeks for A+B combined.
  - (2) A minimal new Nextcloud app that copies only Recognize's Classifier/queue pattern.
  - (3) A separate ExApp with its own TaskProcessing type. This needs AppAPI plus a deploy daemon, which adds friction in rootless Podman.
- This comparison is reasoning from the findings above. Other parts of the research cover the alternatives in detail.

### Gaps
- No empirical benchmarks (CPU time per image, RAM) for CLIP ViT-L/14 + LAION head on 3 CPUs and 3 GB were found. Estimates A–C have no source and need validation with a prototype.
- No public account of someone forking Recognize to add a classifier (blog, forum, GitHub fork with a new model) was found. Search results showed only plain forks (e.g. WestCope/recognize, meichthys/recognize) whose changes were not inspected.
