-- Run under a write freeze. Review records changed since the forward migration before rolling back.
START TRANSACTION;
UPDATE opportunity o JOIN eli_landlord_stage_journal j ON j.id = o.id
SET o.eli_stage = j.old_eli_stage, o.stage = j.old_stage
WHERE o.deleted = 0 AND o.eli_pipeline = 'Landlord & Seller Representation'
  AND o.eli_stage = j.new_stage AND o.stage = j.new_stage;
COMMIT;
