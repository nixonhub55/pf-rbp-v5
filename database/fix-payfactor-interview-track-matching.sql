CREATE OR REPLACE VIEW vw_rbp_interviewTrackStagesMapping AS
WITH RECURSIVE stage_indexes AS (
    SELECT 0 AS n
    UNION ALL
    SELECT n + 1 FROM stage_indexes
    WHERE n + 1 < (SELECT MAX(JSON_LENGTH(jsonStages)) FROM interviewTrackMaster)
),
track_stages AS (
    SELECT track.*,
        JSON_UNQUOTE(JSON_EXTRACT(track.jsonStages, CONCAT('$[', stage_indexes.n, ']'))) AS stageCode
    FROM interviewTrackMaster AS track
    JOIN stage_indexes ON stage_indexes.n < JSON_LENGTH(track.jsonStages)
),
candidate_stages AS (
    SELECT COALESCE(candidate.id, 0) AS stId, track.code, track.name AS trackName,
        track.description, track.deptCode, stage.jsonRoles, stage.name AS stageName,
        stage.type, stage.duration, stage.scArray,
        CASE stage.roleCode
            WHEN '1' THEN source.createdBy
            WHEN '100001' THEN source.hmUser
            WHEN '100002' THEN source.hrUser
            WHEN '100003' THEN executive.identityId
            ELSE '0'
        END AS identityId
    FROM track_stages AS track
    LEFT JOIN vw_rbp_interviewStagesScorecardMapping AS stage ON stage.code = track.stageCode
    LEFT JOIN vw_rbp_source_tracker AS source
      ON source.empTypeCode IS NOT NULL
     AND JSON_CONTAINS(track.jsonWorkMode, JSON_QUOTE(source.empTypeCode)) = 1
     AND (
        (source.departmentCode = track.deptCode AND source.locationCode <> ''
         AND JSON_CONTAINS(track.jsonCenters, JSON_QUOTE(source.locationCode)) = 1)
        OR (JSON_CONTAINS(track.jsonCenters, JSON_QUOTE(CONCAT('PF:', source.centerCode))) = 1
            AND EXISTS (
                SELECT 1 FROM positionMaster AS position
                WHERE position.code = source.code AND position.centerId = source.centerId
                  AND position.empTypeCode = source.empTypeCode AND position.createdBy = 'RBP-PAYFACTOR'
                  AND position.familyCode = track.deptCode
                  AND JSON_CONTAINS(track.jsonLevels, JSON_QUOTE(position.levelCode)) = 1
            ))
     )
    LEFT JOIN sourcingTrackerMaster AS candidate ON candidate.jobReqId = source.jobReqId
    LEFT JOIN identity AS executive ON executive.code = (
        SELECT role.code FROM rbpUserRoles AS role WHERE role.roleId = '100003'
    )
)
SELECT stage.*, CONCAT(interviewer.firstName, ' ', interviewer.middleName, ' ', interviewer.lastName) AS intrvr_fullname
FROM candidate_stages AS stage
LEFT JOIN identity AS interviewer ON interviewer.identityId = stage.identityId;
