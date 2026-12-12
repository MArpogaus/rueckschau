-- Manifest of one Nextcloud user's photos for the photobook engine.
-- Run: psql -At -F '<TAB>' -v ON_ERROR_STOP=1 -v uid=<user> in a read-only
-- session. One row per photo, no header, ORDER BY fileid. Columns:
-- fileid, etag, year, datetaken (local), epoch (UTC), w, h, lat, lon,
-- favorite (t/f), preview (path under appdata_<instanceid>/preview, empty
-- without a 1024 preview), faces, face_max_area (Recognize box share).
SELECT
	m.fileid,
	fc.etag,
	extract(YEAR FROM m.datetaken)::int,
	to_char(m.datetaken, 'YYYY-MM-DD HH24:MI:SS'),
	m.epoch,
	m.w,
	m.h,
	m.lat,
	m.lon,
	EXISTS (
		SELECT 1
		FROM oc_vcategory_to_object o
		JOIN oc_vcategory c ON c.id = o.categoryid
		WHERE o.objid = m.fileid
			AND o.type = 'files'
			AND c.uid = :'uid'
			AND c.type = 'files'
			AND c.category = '_$!<Favorite>!$_'
	),
	coalesce(pv.path, ''),
	coalesce(fd.faces, 0),
	coalesce(fd.face_max_area, 0)
FROM oc_memories m
JOIN oc_filecache fc ON fc.fileid = m.fileid
JOIN oc_storages s ON s.numeric_id = fc.storage
LEFT JOIN LATERAL (
	SELECT concat_ws(
		'/',
		substr(md5(p.file_id::text), 1, 1),
		substr(md5(p.file_id::text), 2, 1),
		substr(md5(p.file_id::text), 3, 1),
		substr(md5(p.file_id::text), 4, 1),
		substr(md5(p.file_id::text), 5, 1),
		substr(md5(p.file_id::text), 6, 1),
		substr(md5(p.file_id::text), 7, 1),
		p.file_id,
		p.width || '-' || p.height || '.' || CASE mt.mimetype
			WHEN 'image/jpeg' THEN 'jpg'
			WHEN 'image/png' THEN 'png'
			WHEN 'image/webp' THEN 'webp'
		END
	) AS path
	FROM oc_previews p
	JOIN oc_mimetypes mt ON mt.id = p.mimetype_id
	WHERE p.file_id = m.fileid
		AND NOT p.cropped
		AND NOT p.max
		AND greatest(p.width, p.height) = 1024
		AND p.version_id = -1
		AND mt.mimetype IN ('image/jpeg', 'image/png', 'image/webp')
	ORDER BY p.id
	LIMIT 1
) pv ON TRUE
LEFT JOIN LATERAL (
	SELECT
		count(*) AS faces,
		max(d.width * d.height) AS face_max_area
	FROM oc_recognize_face_detections d
	WHERE d.file_id = m.fileid AND d.user_id = :'uid'
) fd ON TRUE
WHERE s.id = 'home::' || :'uid'
	AND fc.path LIKE 'files/%'
	AND NOT m.isvideo
	AND NOT m.orphan
ORDER BY m.fileid;
