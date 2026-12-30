ALTER TABLE facturacion_receptores
    ADD COLUMN ID_PACIENTE INT(11) NULL AFTER RFC,
    ADD KEY ix_facturacion_receptor_paciente (ID_PACIENTE),
    ADD CONSTRAINT fk_facturacion_receptor_paciente
        FOREIGN KEY (ID_PACIENTE) REFERENCES pacientes (ID_PACIENTE)
        ON UPDATE CASCADE
        ON DELETE SET NULL;

UPDATE facturacion_receptores AS receptor
JOIN (
    SELECT RFC, MIN(ID_PACIENTE) AS ID_PACIENTE
    FROM pacientes
    WHERE RFC IS NOT NULL AND RFC <> ''
    GROUP BY RFC
    HAVING COUNT(*) = 1
) AS paciente_unico ON paciente_unico.RFC = receptor.RFC
SET receptor.ID_PACIENTE = paciente_unico.ID_PACIENTE;
