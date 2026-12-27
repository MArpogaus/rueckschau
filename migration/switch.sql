create table rueckschau_old_faces as
    select * from oc_recognize_face_detections where user_id = :'user';
create table rueckschau_old_covers as
    select * from oc_memories_covers where uid = :'user' and clustertype = 'recognize';
create table rueckschau_old_groups as
    select * from oc_recognize_face_clusters where user_id = :'user';
delete from oc_recognize_face_detections where user_id = :'user';
alter table rueckschau_new_faces
    add id bigint default nextval('oc_recognize_face_detections_id_seq');
insert into oc_recognize_face_detections
    (id, user_id, file_id, x, y, width, height, cluster_id, threshold, face_vector)
    select id, :'user', file_id, x, y, width, height, cluster_id, 0, vector
    from rueckschau_new_faces;
update oc_memories_covers c set objectid = n.id
    from rueckschau_new_faces n
    where n.old_id = c.objectid and c.uid = :'user' and c.clustertype = 'recognize';
delete from oc_memories_covers c
    where c.uid = :'user' and c.clustertype = 'recognize'
    and not exists (select from rueckschau_new_faces n where n.id = c.objectid);
