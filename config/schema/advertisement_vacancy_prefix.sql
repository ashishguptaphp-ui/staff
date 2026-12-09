ALTER TABLE post_advertisement_vacancies
    ADD COLUMN IF NOT EXISTS prefix VARCHAR(2);

UPDATE post_advertisement_vacancies AS vacancies
SET prefix = ddo_vacant_master.prefix
FROM ddo_vacant_master
WHERE vacancies.post_id = ddo_vacant_master.id
  AND vacancies.prefix IS NULL;
