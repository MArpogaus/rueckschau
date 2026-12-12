\echo 'Photos of the user per year (home storage, files/, no videos, no orphans)'
SELECT
	extract(YEAR FROM m.datetaken)::int AS year,
	count(*) AS photos,
	count(*) FILTER (WHERE fav.objid IS NOT NULL) AS favorites,
	count(*) FILTER (WHERE p1024.file_id IS NOT NULL) AS preview_1024,
	count(*) FILTER (WHERE p1024.file_id IS NULL) AS no_1024,
	count(*) FILTER (WHERE p1024.file_id IS NULL AND pmax.file_id IS NOT NULL)
		AS max_only,
	count(*) FILTER (WHERE pany.file_id IS NULL) AS no_preview_row,
	round(sum(fc.size) FILTER (WHERE p1024.file_id IS NULL) / 1e9, 1)
		AS no_1024_gb,
	count(*) FILTER (WHERE m.exif NOT LIKE '%DateTimeOriginal%') AS no_exif_date,
	count(*) FILTER (WHERE fd.file_id IS NOT NULL) AS with_faces,
	count(*) FILTER (WHERE m.lat IS NOT NULL) AS with_gps,
	count(*) FILTER (WHERE pl.fileid IS NOT NULL) AS with_place
FROM oc_memories m
JOIN oc_filecache fc ON fc.fileid = m.fileid
JOIN oc_storages s ON s.numeric_id = fc.storage
LEFT JOIN (
	SELECT DISTINCT o.objid
	FROM oc_vcategory_to_object o
	JOIN oc_vcategory c ON c.id = o.categoryid
	WHERE o.type = 'files' AND c.uid = :'uid' AND c.type = 'files'
		AND c.category = '_$!<Favorite>!$_'
) fav ON fav.objid = m.fileid
LEFT JOIN (
	SELECT DISTINCT file_id FROM oc_previews
	WHERE NOT cropped AND NOT max AND greatest(width, height) = 1024
		AND version_id = -1
) p1024 ON p1024.file_id = m.fileid
LEFT JOIN (
	SELECT DISTINCT file_id FROM oc_previews WHERE max AND version_id = -1
) pmax ON pmax.file_id = m.fileid
LEFT JOIN (SELECT DISTINCT file_id FROM oc_previews) pany
	ON pany.file_id = m.fileid
LEFT JOIN (
	SELECT DISTINCT file_id FROM oc_recognize_face_detections
	WHERE user_id = :'uid'
) fd ON fd.file_id = m.fileid
LEFT JOIN (
	SELECT DISTINCT mp.fileid
	FROM oc_memories_places mp
	JOIN oc_memories_planet pp ON pp.osm_id = mp.osm_id
	WHERE pp.admin_level BETWEEN 2 AND 8
) pl ON pl.fileid = m.fileid
WHERE s.id = 'home::' || :'uid'
	AND fc.path LIKE 'files/%'
	AND NOT m.isvideo
	AND NOT m.orphan
GROUP BY 1
ORDER BY 1;

\echo 'Indexed photos outside the home storage of the user (not exported)'
SELECT s.id AS storage, count(*) AS photos
FROM oc_memories m
JOIN oc_filecache fc ON fc.fileid = m.fileid
JOIN oc_storages s ON s.numeric_id = fc.storage
WHERE NOT m.isvideo AND NOT m.orphan
	AND (s.id <> 'home::' || :'uid' OR fc.path NOT LIKE 'files/%')
GROUP BY 1
ORDER BY 2 DESC;

\echo 'Favorite images and videos of the user that Memories has not indexed (not exported)'
SELECT count(*) AS favorites_not_indexed
FROM oc_vcategory_to_object o
JOIN oc_vcategory c ON c.id = o.categoryid
JOIN oc_filecache fc ON fc.fileid = o.objid
JOIN oc_mimetypes mp ON mp.id = fc.mimepart AND mp.mimetype IN ('image', 'video')
LEFT JOIN oc_memories m ON m.fileid = o.objid
WHERE o.type = 'files' AND c.uid = :'uid' AND c.type = 'files'
	AND c.category = '_$!<Favorite>!$_' AND m.fileid IS NULL;
