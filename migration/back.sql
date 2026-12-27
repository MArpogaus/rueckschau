begin;
select 1 / (count(*) = 0)::int as same_user from rueckschau_old_faces where user_id <> :'user';
delete from oc_recognize_face_detections where user_id = :'user';
insert into oc_recognize_face_detections select * from rueckschau_old_faces;
delete from oc_recognize_face_clusters where user_id = :'user';
insert into oc_recognize_face_clusters select * from rueckschau_old_groups;
delete from oc_memories_covers where uid = :'user' and clustertype = 'recognize';
insert into oc_memories_covers select * from rueckschau_old_covers;
drop table rueckschau_old_faces, rueckschau_old_covers, rueckschau_old_groups,
    rueckschau_new_faces;
commit;
