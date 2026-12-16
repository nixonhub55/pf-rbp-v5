CREATE TABLE IF NOT EXISTS rbpPayfactorPositionSalaryBand (
    positionCode VARCHAR(20) NOT NULL,
    departmentCode VARCHAR(30) NOT NULL,
    bandId INT NOT NULL,
    PRIMARY KEY (positionCode, departmentCode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
