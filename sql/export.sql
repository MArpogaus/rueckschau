WITH roots AS (
	SELECT s.numeric_id AS storage, 'files' AS path
	FROM oc_storages s
	WHERE s.id = 'home::' || :'uid'
	UNION
	SELECT fc.storage, fc.path
	FROM oc_share sh
	JOIN oc_filecache fc ON fc.fileid = sh.file_source
		AND left(fc.path, 6) = 'files/'
	LEFT JOIN oc_share usergroup ON usergroup.parent = sh.id
		AND usergroup.share_type = 2
		AND usergroup.share_with = :'uid'
	WHERE sh.item_type IN ('file', 'folder')
		AND (sh.expiration IS NULL OR sh.expiration > now())
		AND (
			(sh.share_type = 0 AND sh.share_with = :'uid')
			OR (sh.share_type = 1 AND sh.share_with IN (
				SELECT gid FROM oc_group_user WHERE uid = :'uid'
			))
		)
		AND coalesce(usergroup.accepted, sh.accepted) = 1
		AND coalesce(usergroup.permissions, sh.permissions) & 1 = 1
),
language AS (
	SELECT split_part(max(configvalue), '_', 1) AS code
	FROM oc_preferences
	WHERE userid = :'uid' AND appid = 'core' AND configkey = 'lang'
),
country AS MATERIALIZED (
	SELECT
		pp.osm_id,
		translate(coalesce(
			nullif(names.list ->> language.code, ''),
			nullif(names.list ->> 'en', ''),
			pp.name
		), E'\t\n\r', '   ') AS name
	FROM oc_memories_planet pp
	CROSS JOIN language
	CROSS JOIN LATERAL (
		SELECT CASE WHEN pp.other_names IS JSON OBJECT THEN pp.other_names::jsonb END AS list
	) names
	WHERE pp.admin_level = 2
)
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
	fv.favorite AS favorite,
	coalesce(pv.path, '') AS preview,
	coalesce(fd.faces, 0) AS faces,
	coalesce(fd.face_max_area, 0) AS face_max_area,
	coalesce(pl.name, '') AS place,
	EXISTS (
		SELECT 1
		FROM oc_storages s
		WHERE s.numeric_id = fc.storage AND s.id = 'home::' || :'uid'
	) AS own,
	fv.favorite AND EXISTS (
		SELECT 1
		FROM oc_rueckschau_decisions d
		WHERE d.user_id = :'uid'
			AND d.kind = 'favorite-feed'
			AND d.object = m.fileid::text
	) AS feed_favorite,
	coalesce(co.name, '') AS country,
	coalesce(who.names, '[]') AS people
FROM oc_memories m
JOIN oc_filecache fc ON fc.fileid = m.fileid
CROSS JOIN LATERAL (
	SELECT EXISTS (
		SELECT 1
		FROM oc_vcategory_to_object o
		JOIN oc_vcategory c ON c.id = o.categoryid
		WHERE o.objid = m.fileid
			AND o.type = 'files'
			AND c.uid = :'uid'
			AND c.type = 'files'
			AND c.category = '_$!<Favorite>!$_'
	) AS favorite
) fv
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
LEFT JOIN LATERAL (
	SELECT country.name
	FROM oc_memories_places mp
	JOIN country ON country.osm_id = mp.osm_id
	WHERE mp.fileid = m.fileid
	ORDER BY country.osm_id
	LIMIT 1
) co ON TRUE
LEFT JOIN LATERAL (
	SELECT jsonb_agg(DISTINCT c.title)::text AS names
	FROM oc_recognize_face_detections d
	JOIN oc_recognize_face_clusters c ON c.id = d.cluster_id
	WHERE d.file_id = m.fileid
		AND d.user_id = :'uid'
		AND c.user_id = :'uid'
		AND c.title <> ''
) who ON TRUE
WHERE EXISTS (
		SELECT 1
		FROM roots r
		WHERE r.storage = fc.storage
			AND (fc.path = r.path OR left(fc.path, length(r.path) + 1) = r.path || '/')
	)
	AND NOT m.isvideo
	AND NOT m.orphan
ORDER BY m.fileid;
