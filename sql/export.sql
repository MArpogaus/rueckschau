SELECT
	m.fileid AS fileid,
	fc.etag AS etag,
	extract(YEAR FROM m.datetaken)::int AS year,
	to_char(m.datetaken, 'YYYY-MM-DD HH24:MI:SS') AS datetaken,
	m.epoch AS epoch,
	m.w AS w,
	m.h AS h,
	m.lat AS lat,
	m.lon AS lon,
	EXISTS (
		SELECT 1
		FROM oc_vcategory_to_object o
		JOIN oc_vcategory c ON c.id = o.categoryid
		WHERE o.objid = m.fileid
			AND o.type = 'files'
			AND c.uid = :'uid'
			AND c.type = 'files'
			AND c.category = '_$!<Favorite>!$_'
	) AS favorite,
	coalesce(pv.path, '') AS preview,
	coalesce(fd.faces, 0) AS faces,
	coalesce(fd.face_max_area, 0) AS face_max_area,
	coalesce(pl.name, '') AS place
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
LEFT JOIN LATERAL (
	SELECT translate(pp.name, E'\t\n\r', '   ') AS name
	FROM oc_memories_places mp
	JOIN oc_memories_planet pp ON pp.osm_id = mp.osm_id
	WHERE mp.fileid = m.fileid AND pp.admin_level BETWEEN 2 AND 8
	ORDER BY pp.admin_level DESC, pp.osm_id
	LIMIT 1
) pl ON TRUE
WHERE s.id = 'home::' || :'uid'
	AND fc.path LIKE 'files/%'
	AND NOT m.isvideo
	AND NOT m.orphan
ORDER BY m.fileid;
