-- 0012_orphan_threads.sql
--
-- Deleting an account together with its pastes left the replies of other people
-- without their thread root: their authors could not delete them, and the trash
-- and its purge ignored them (ROB-27). The first reply of each of those branches
-- becomes the root of its own thread, as thread_split_from_account() does since
-- 1.5. A single statement: there is nothing to resume, and it changes nothing
-- when it runs again.

UPDATE entries
JOIN (
    WITH RECURSIVE branch (id, root_id, depth) AS (
        SELECT reply.id, reply.id, 0
        FROM entries reply
        LEFT JOIN entries root ON root.id = reply.root_id
        WHERE reply.root_id IS NOT NULL AND root.id IS NULL AND reply.parent_id IS NULL
        UNION ALL
        SELECT child.id, branch.root_id, branch.depth + 1
        FROM branch
        JOIN entries child ON child.parent_id = branch.id
    )
    SELECT id, root_id, depth FROM branch
) AS moved ON moved.id = entries.id
SET entries.root_id = moved.root_id, entries.depth = moved.depth;
