<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/paginador.php';
require_once __DIR__ . '/validacion.php';

/**
 * Funciones de acceso y manipulación de datos en MySQL/TiDB.
 */

// ==========================================
// VUELOS
// ==========================================

/**
 * Indica si un vuelo todavía no partió.
 */
function fechaHoraVueloEsFutura(string $fecha, string $hora): bool
{
    if (preg_match('/^\d{2}:\d{2}$/', $hora)) {
        $hora .= ':00';
    }

    $salida = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $fecha . ' ' . $hora);
    $errores = DateTimeImmutable::getLastErrors();

    if ($salida === false || ($errores !== false && ($errores['warning_count'] > 0 || $errores['error_count'] > 0))) {
        return false;
    }

    return $salida > new DateTimeImmutable('now');
}

/**
 * La fecha de nacimiento debe ser real, no futura y razonable.
 */
function fechaNacimientoEsValida(string $fechaNacimiento): bool
{
    $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $fechaNacimiento);
    $errores = DateTimeImmutable::getLastErrors();

    if ($fecha === false || ($errores !== false && ($errores['warning_count'] > 0 || $errores['error_count'] > 0))) {
        return false;
    }

    $hoy = new DateTimeImmutable('today');
    return $fecha <= $hoy && $fecha >= $hoy->modify('-120 years');
}

/**
 * Valida coherencia de un rango de fechas (Y-m-d). Devuelve null si es válido o mensaje de error.
 */
function validarRangoFechas(?string $inicio, ?string $fin, bool $exigirFinNoPasado = true): ?string
{
    $parse = static function (?string $valor): ?DateTimeImmutable {
        if ($valor === null || $valor === '') {
            return null;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $valor);
        $err = DateTimeImmutable::getLastErrors();
        if ($dt === false || ($err !== false && ($err['warning_count'] > 0 || $err['error_count'] > 0))) {
            return null;
        }
        return $dt;
    };

    $dtInicio = $parse($inicio);
    if ($inicio !== null && $inicio !== '' && $dtInicio === null) {
        return 'La fecha de inicio ingresada no es válida.';
    }

    $dtFin = $parse($fin);
    if ($fin !== null && $fin !== '' && $dtFin === null) {
        return 'La fecha de fin/expiración ingresada no es válida.';
    }

    if ($dtInicio !== null && $dtFin !== null && $dtFin < $dtInicio) {
        return 'La fecha de finalización no puede ser anterior a la fecha de inicio.';
    }

    if ($exigirFinNoPasado && $dtFin !== null && $dtFin < new DateTimeImmutable('today')) {
        return 'La fecha de finalización no puede estar en el pasado.';
    }

    return null;
}

function contarTotalVuelos(
    ?string $origen = null,
    ?string $destino = null,
    ?string $fecha = null,
    ?int $aerolineaId = null,
    ?float $precioMax = null
): int {
    try {
        $db = Database::getConnection();
        $sql = "SELECT COUNT(*) FROM vuelos v
                INNER JOIN aerolineas a ON v.codAerolinea = a.codAerolinea
                WHERE TIMESTAMP(v.fechaSalidaVuelo, v.horaSalidaVuelo) > NOW()";
        $params = [];

        if (!empty($origen)) {
            $sql .= " AND v.origenVuelo LIKE ?";
            $params[] = '%' . $origen . '%';
        }

        if (!empty($destino)) {
            $sql .= " AND v.destinoVuelo LIKE ?";
            $params[] = '%' . $destino . '%';
        }

        if (!empty($fecha)) {
            $sql .= " AND v.fechaSalidaVuelo = ?";
            $params[] = $fecha;
        }

        if (!empty($aerolineaId)) {
            $sql .= " AND v.codAerolinea = ?";
            $params[] = $aerolineaId;
        }

        if (!empty($precioMax) && $precioMax > 0) {
            $sql .= " AND v.precioVuelo <= ?";
            $params[] = $precioMax;
        }

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log("Error al contar vuelos: " . $e->getMessage());
        return 0;
    }
}

function obtenerVuelos(
    ?string $origen = null,
    ?string $destino = null,
    ?string $fecha = null,
    ?int $aerolineaId = null,
    ?float $precioMax = null,
    string $orden = 'precio_asc',
    ?int $limite = null,
    int $offset = 0
): array {
    try {
        $db = Database::getConnection();
        $sql = "SELECT v.*, a.nombreAerolinea, a.codigoIATA, a.codPais
                FROM vuelos v
                INNER JOIN aerolineas a ON v.codAerolinea = a.codAerolinea
                WHERE TIMESTAMP(v.fechaSalidaVuelo, v.horaSalidaVuelo) > NOW()";
        $params = [];

        if (!empty($origen)) {
            $sql .= " AND v.origenVuelo LIKE ?";
            $params[] = '%' . $origen . '%';
        }

        if (!empty($destino)) {
            $sql .= " AND v.destinoVuelo LIKE ?";
            $params[] = '%' . $destino . '%';
        }

        if (!empty($fecha)) {
            $sql .= " AND v.fechaSalidaVuelo = ?";
            $params[] = $fecha;
        }

        if (!empty($aerolineaId)) {
            $sql .= " AND v.codAerolinea = ?";
            $params[] = $aerolineaId;
        }

        if (!empty($precioMax) && $precioMax > 0) {
            $sql .= " AND v.precioVuelo <= ?";
            $params[] = $precioMax;
        }

        switch ($orden) {
            case 'precio_desc':
                $sql .= " ORDER BY v.precioVuelo DESC";
                break;
            case 'fecha_asc':
                $sql .= " ORDER BY v.fechaSalidaVuelo ASC, v.horaSalidaVuelo ASC";
                break;
            case 'asientos_desc':
                $sql .= " ORDER BY v.asientosDisponibles DESC";
                break;
            case 'precio_asc':
            default:
                $sql .= " ORDER BY v.precioVuelo ASC";
                break;
        }

        if ($limite !== null && $limite > 0) {
            $sql .= " LIMIT " . (int)$limite . " OFFSET " . (int)$offset;
        }

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener vuelos: " . $e->getMessage());
        return [];
    }
}

function obtenerVueloPorId(int $codVuelo): ?array
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT v.*, a.nombreAerolinea, a.codigoIATA, a.descripcionAerolinea, a.codPais
                               FROM vuelos v
                               INNER JOIN aerolineas a ON v.codAerolinea = a.codAerolinea
                               WHERE v.codVuelo = ? LIMIT 1");
        $stmt->execute([$codVuelo]);
        $res = $stmt->fetch();
        return $res ?: null;
    } catch (Throwable $e) {
        error_log("Error al obtener vuelo por ID: " . $e->getMessage());
        return null;
    }
}

function obtenerVueloPorIdDeCeo(int $codVuelo, int $codUsuarioCeo): ?array
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("
            SELECT v.*, a.nombreAerolinea, a.codigoIATA,
                   a.descripcionAerolinea, a.codPais
            FROM vuelos v
            INNER JOIN aerolineas a ON v.codAerolinea = a.codAerolinea
            WHERE v.codVuelo = ?
              AND a.codUsuarioCeo = ?
            LIMIT 1
        ");
        $stmt->execute([$codVuelo, $codUsuarioCeo]);
        $res = $stmt->fetch();

        return $res ?: null;
    } catch (Throwable $e) {
        error_log("Error al obtener vuelo por CEO: " . $e->getMessage());
        return null;
    }
}
// ==========================================
// AEROLÍNEAS
// ==========================================

function obtenerAerolineas(): array
{
    try {
        $db = Database::getConnection();
        $sql = "SELECT a.*, u.nombreUsuario AS nombreCeo, u.emailUsuario AS emailCeo,
                       (SELECT COUNT(*) FROM vuelos v WHERE v.codAerolinea = a.codAerolinea) AS totalVuelos,
                       (SELECT MIN(precioVuelo) FROM vuelos v WHERE v.codAerolinea = a.codAerolinea) AS precioMinimo
                FROM aerolineas a
                LEFT JOIN usuarios u ON a.codUsuarioCeo = u.codUsuario
                ORDER BY a.nombreAerolinea ASC";
        return $db->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener aerolíneas: " . $e->getMessage());
        return [];
    }
}

function obtenerAerolineaPorId(int $codAerolinea): ?array
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT a.*, u.nombreUsuario AS nombreCeo, u.emailUsuario AS emailCeo
                               FROM aerolineas a
                               LEFT JOIN usuarios u ON a.codUsuarioCeo = u.codUsuario
                               WHERE a.codAerolinea = ? LIMIT 1");
        $stmt->execute([$codAerolinea]);
        $res = $stmt->fetch();
        return $res ?: null;
    } catch (Throwable $e) {
        error_log("Error al obtener aerolínea por ID: " . $e->getMessage());
        return null;
    }
}

// ==========================================
// PROMOCIONES
// ==========================================

function obtenerPromocionesAprobadas(): array
{
    try {
        $db = Database::getConnection();
        $sql = "SELECT p.*, a.nombreAerolinea, a.codigoIATA
                FROM promociones p
                INNER JOIN aerolineas a ON p.codAerolinea = a.codAerolinea
                WHERE p.estadoPromocion = 'aprobada'
                  AND (p.fechaInicio IS NULL OR p.fechaInicio <= CURRENT_DATE)
                  AND (p.fechaFin IS NULL OR p.fechaFin >= CURRENT_DATE)
                ORDER BY p.descuentoPromocion DESC";
        return $db->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener promociones aprobadas: " . $e->getMessage());
        return [];
    }
}

function obtenerPromocionesPorAerolinea(int $codAerolinea): array
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT p.*, a.nombreAerolinea
                               FROM promociones p
                               INNER JOIN aerolineas a ON p.codAerolinea = a.codAerolinea
                               WHERE p.codAerolinea = ? AND p.estadoPromocion = 'aprobada'
                                 AND (p.fechaInicio IS NULL OR p.fechaInicio <= CURRENT_DATE)
                                 AND (p.fechaFin IS NULL OR p.fechaFin >= CURRENT_DATE)
                               ORDER BY p.descuentoPromocion DESC");
        $stmt->execute([$codAerolinea]);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener promociones de aerolínea: " . $e->getMessage());
        return [];
    }
}

/**
 * Promoción vigente de cada aerolínea, indexada por codAerolinea (para el listado de vuelos).
 * Si por datos viejos hubiera más de una, se toma la de mayor descuento.
 */
function obtenerPromocionVigentePorAerolinea(): array
{
    $mapa = [];
    foreach (obtenerPromocionesAprobadas() as $promo) {
        $mapa[(int)$promo['codAerolinea']] ??= $promo;
    }
    return $mapa;
}

/**
 * Devuelve la promoción solo si se puede aplicar a un vuelo de esa aerolínea:
 * aprobada, de la misma aerolínea y vigente hoy. Si no, null.
 */
function obtenerPromocionAplicable(int $codPromocion, int $codAerolinea): ?array
{
    foreach (obtenerPromocionesPorAerolinea($codAerolinea) as $promo) {
        if ((int)$promo['codPromocion'] === $codPromocion) {
            return $promo;
        }
    }
    return null;
}

/**
 * Regla de negocio: sólo una promoción vigente por aerolínea en un momento dado.
 * Busca otra promoción aprobada de la misma aerolínea cuyas fechas se superpongan con la indicada.
 */
function buscarPromocionAprobadaSuperpuesta(int $codPromocion): ?array
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT otra.codPromocion, otra.descripcionPromocion, otra.fechaInicio, otra.fechaFin
                              FROM promociones p
                              INNER JOIN promociones otra
                                      ON otra.codAerolinea = p.codAerolinea
                                     AND otra.codPromocion <> p.codPromocion
                                     AND otra.estadoPromocion = 'aprobada'
                              WHERE p.codPromocion = ?
                                AND (otra.fechaFin IS NULL OR otra.fechaFin >= CURRENT_DATE)
                                AND (p.fechaFin IS NULL OR otra.fechaInicio IS NULL OR otra.fechaInicio <= p.fechaFin)
                                AND (otra.fechaFin IS NULL OR p.fechaInicio IS NULL OR p.fechaInicio <= otra.fechaFin)
                              ORDER BY otra.fechaInicio
                              LIMIT 1");
        $stmt->execute([$codPromocion]);
        return $stmt->fetch() ?: null;
    } catch (Throwable $e) {
        error_log("Error al verificar superposición de promociones: " . $e->getMessage());
        return null;
    }
}

function obtenerTodasPromociones(): array
{
    try {
        $db = Database::getConnection();
        $sql = "SELECT p.*, a.nombreAerolinea, a.codigoIATA
                FROM promociones p
                INNER JOIN aerolineas a ON p.codAerolinea = a.codAerolinea
                ORDER BY p.codPromocion DESC";
        return $db->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener todas las promociones: " . $e->getMessage());
        return [];
    }
}

// ==========================================
// NOVEDADES
// ==========================================

function obtenerNovedadesVigentes(): array
{
    try {
        $db = Database::getConnection();
        $sql = "SELECT n.*, u.nombreUsuario AS publicadoPor
                FROM novedades n
                LEFT JOIN usuarios u ON n.codUsuarioAdmin = u.codUsuario
                WHERE n.fechaExpiracionNovedad >= CURRENT_DATE
                ORDER BY n.fechaPublicacionNovedad DESC";
        return $db->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener novedades vigentes: " . $e->getMessage());
        return [];
    }
}

function obtenerTodasNovedades(): array
{
    try {
        $db = Database::getConnection();
        $sql = "SELECT n.*, u.nombreUsuario AS publicadoPor
                FROM novedades n
                LEFT JOIN usuarios u ON n.codUsuarioAdmin = u.codUsuario
                ORDER BY n.codNovedad DESC";
        return $db->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener todas las novedades: " . $e->getMessage());
        return [];
    }
}

// ==========================================
// RESERVAS Y COMPRAS
// ==========================================

function contarTotalReservasPorUsuario(int $codUsuario, ?string $estado = null): int
{
    try {
        $db = Database::getConnection();
        $sql = "SELECT COUNT(*) FROM reservas WHERE codUsuario = ?";
        $params = [$codUsuario];

        if (!empty($estado)) {
            $sql .= " AND estadoReserva = ?";
            $params[] = $estado;
        }

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log("Error al contar reservas de usuario: " . $e->getMessage());
        return 0;
    }
}

/**
 * Marca como 'cancelada' las reservas 'pendiente de pago' cuyo vuelo ya partió
 * y libera los asientos correspondientes.
 */
/** Horas que tiene el pasajero para pagar una reserva antes de que se cancele sola. */
const HORAS_LIMITE_PAGO_RESERVA = 72;

/**
 * Cancela las reservas 'pendiente de pago' que:
 *  - cumplieron 72 horas desde que se hicieron sin que se registre el pago, o
 *  - cuyo vuelo ya partió.
 * Devuelve el asiento al vuelo. Sin $codUsuario procesa las reservas de todos los usuarios.
 */
function expirarReservasVencidas(?int $codUsuario = null): int
{
    try {
        $db = Database::getConnection();
        $db->beginTransaction();

        $sql = "SELECT r.codReserva, r.codVuelo
                FROM reservas r
                INNER JOIN vuelos v ON r.codVuelo = v.codVuelo
                WHERE r.estadoReserva = 'pendiente de pago'
                  AND (r.fechaReserva <= NOW() - INTERVAL " . HORAS_LIMITE_PAGO_RESERVA . " HOUR
                       OR TIMESTAMP(v.fechaSalidaVuelo, v.horaSalidaVuelo) <= NOW())";
        $params = [];
        if ($codUsuario !== null) {
            $sql .= " AND r.codUsuario = ?";
            $params[] = $codUsuario;
        }
        $sql .= " FOR UPDATE";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $vencidas = $stmt->fetchAll();

        if (empty($vencidas)) {
            $db->commit();
            return 0;
        }

        $updRes = $db->prepare("UPDATE reservas SET estadoReserva = 'cancelada' WHERE codReserva = ?");
        $updVuelo = $db->prepare("UPDATE vuelos SET asientosDisponibles = asientosDisponibles + 1 WHERE codVuelo = ?");

        foreach ($vencidas as $v) {
            $updRes->execute([(int)$v['codReserva']]);
            $updVuelo->execute([(int)$v['codVuelo']]);
        }

        $db->commit();
        return count($vencidas);
    } catch (Throwable $e) {
        if (isset($db) && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log("Error al expirar reservas vencidas: " . $e->getMessage());
        return 0;
    }
}

/** Momento (timestamp) en que vence el plazo de pago de una reserva. */
function vencimientoPagoReserva(string $fechaReserva): int
{
    return (int)strtotime($fechaReserva) + HORAS_LIMITE_PAGO_RESERVA * 3600;
}

/**
 * Corre la cancelación automática para todo el sistema como mucho una vez por minuto
 * (se llama en cada pedido desde index.php; no hace falta un cron).
 */
function expirarReservasVencidasGlobal(): void
{
    $marca = sys_get_temp_dir() . '/condor_expiracion_reservas.txt';
    $ultima = @filemtime($marca);
    if ($ultima !== false && $ultima > time() - 60) {
        return;
    }
    @touch($marca);
    expirarReservasVencidas();
}

function obtenerReservasPorUsuario(
    int $codUsuario,
    ?string $estado = null,
    ?int $limite = null,
    int $offset = 0
): array {
    expirarReservasVencidas($codUsuario);
    try {
        $db = Database::getConnection();
        $sql = "SELECT r.*, v.origenVuelo, v.destinoVuelo, v.fechaSalidaVuelo, v.horaSalidaVuelo, v.precioVuelo,
                       a.nombreAerolinea, a.codigoIATA, p.descripcionPromocion, p.descuentoPromocion
                FROM reservas r
                INNER JOIN vuelos v ON r.codVuelo = v.codVuelo
                INNER JOIN aerolineas a ON v.codAerolinea = a.codAerolinea
                LEFT JOIN promociones p ON r.codPromocion = p.codPromocion
                WHERE r.codUsuario = ?";
        $params = [$codUsuario];

        if (!empty($estado)) {
            $sql .= " AND r.estadoReserva = ?";
            $params[] = $estado;
        }

        $sql .= " ORDER BY r.fechaReserva DESC";

        if ($limite !== null && $limite > 0) {
            $sql .= " LIMIT " . (int)$limite . " OFFSET " . (int)$offset;
        }

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener reservas de usuario: " . $e->getMessage());
        return [];
    }
}

function obtenerReservaPorId(int $codReserva): ?array
{
    try {
        $db = Database::getConnection();
        $sql = "SELECT r.*, u.nombreUsuario, u.emailUsuario, u.telefonoUsuario,
                       v.origenVuelo, v.destinoVuelo, v.fechaSalidaVuelo, v.horaSalidaVuelo, v.precioVuelo, v.asientosDisponibles,
                       a.nombreAerolinea, a.codigoIATA, a.descripcionAerolinea,
                       p.descripcionPromocion, p.descuentoPromocion
                FROM reservas r
                INNER JOIN usuarios u ON r.codUsuario = u.codUsuario
                INNER JOIN vuelos v ON r.codVuelo = v.codVuelo
                INNER JOIN aerolineas a ON v.codAerolinea = a.codAerolinea
                LEFT JOIN promociones p ON r.codPromocion = p.codPromocion
                WHERE r.codReserva = ? LIMIT 1";
        $stmt = $db->prepare($sql);
        $stmt->execute([$codReserva]);
        $res = $stmt->fetch();
        if ($res && $res['estadoReserva'] === 'pendiente de pago') {
            $tsVuelo = strtotime($res['fechaSalidaVuelo'] . ' ' . $res['horaSalidaVuelo']);
            $vencePago = vencimientoPagoReserva($res['fechaReserva']);
            if (($tsVuelo !== false && $tsVuelo <= time()) || $vencePago <= time()) {
                if (expirarReservasVencidas((int)$res['codUsuario']) > 0) {
                    $stmt->execute([$codReserva]);
                    $res = $stmt->fetch();
                }
            }
        }
        return $res ?: null;
    } catch (Throwable $e) {
        error_log("Error al obtener reserva: " . $e->getMessage());
        return null;
    }
}

/**
 * Crea una reserva en estado 'pendiente de pago' y decrementa el asiento disponible.
 */
function crearReserva(int $codUsuario, int $codVuelo, ?int $codPromocion, float $precioFinal, array $pasajero = []): ?int
{
    try {
        $db = Database::getConnection();
        $db->beginTransaction();

        // 1. Verificar cupos y que el vuelo todavía no haya partido.
        $stmt = $db->prepare("SELECT asientosDisponibles, fechaSalidaVuelo, horaSalidaVuelo
                              FROM vuelos WHERE codVuelo = ? FOR UPDATE");
        $stmt->execute([$codVuelo]);
        $vuelo = $stmt->fetch();
        $asientos = (int)($vuelo['asientosDisponibles'] ?? 0);

        if (!$vuelo || $asientos <= 0 || !fechaHoraVueloEsFutura($vuelo['fechaSalidaVuelo'], $vuelo['horaSalidaVuelo'])) {
            $db->rollBack();
            return null; // Sin cupo
        }

        // 2. Decrementar asiento disponible en vuelo
        $stmt = $db->prepare("UPDATE vuelos SET asientosDisponibles = asientosDisponibles - 1 WHERE codVuelo = ?");
        $stmt->execute([$codVuelo]);

        // 3. Insertar reserva con estado 'pendiente de pago'
        $stmt = $db->prepare("INSERT INTO reservas (codUsuario, codVuelo, codPromocion, fechaReserva, precioFinal, estadoReserva,
                                                    nombrePasajero, dniPasajero, emailPasajero, telefonoPasajero)
                              VALUES (?, ?, ?, NOW(), ?, 'pendiente de pago', ?, ?, ?, ?)");
        $stmt->execute([
            $codUsuario, $codVuelo, $codPromocion ?: null, $precioFinal,
            $pasajero['nombre'] ?? null, $pasajero['dni'] ?? null, $pasajero['email'] ?? null, $pasajero['telefono'] ?? null,
        ]);
        $codReserva = (int) $db->lastInsertId();

        $db->commit();
        return $codReserva;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log("Error al crear reserva: " . $e->getMessage());
        return null;
    }
}

/**
 * Confirma el pago de la reserva pasando a 'confirmada' (Compra).
 */
function confirmarPagoReserva(int $codReserva, int $codUsuario): bool
{
    try {
        expirarReservasVencidas($codUsuario);
        $db = Database::getConnection();
        $stmt = $db->prepare("UPDATE reservas r
                              INNER JOIN vuelos v ON r.codVuelo = v.codVuelo
                              SET r.estadoReserva = 'confirmada'
                              WHERE r.codReserva = ?
                                AND r.codUsuario = ?
                                AND r.estadoReserva = 'pendiente de pago'
                                AND r.fechaReserva > NOW() - INTERVAL " . HORAS_LIMITE_PAGO_RESERVA . " HOUR
                                AND TIMESTAMP(v.fechaSalidaVuelo, v.horaSalidaVuelo) > NOW()");
        return $stmt->execute([$codReserva, $codUsuario]) && $stmt->rowCount() > 0;
    } catch (Throwable $e) {
        error_log("Error al confirmar pago: " . $e->getMessage());
        return false;
    }
}

/**
 * Cancela una reserva con la regla estricta de negocio:
 * "Un usuario podrá cancelar una reserva hasta 72 horas antes de la salida del vuelo".
 * Al cancelar, se re-incrementa el asiento disponible.
 */
function cancelarReserva(int $codReserva, int $codUsuario): array
{
    try {
        $db = Database::getConnection();
        $db->beginTransaction();

        $stmt = $db->prepare("SELECT r.*, v.fechaSalidaVuelo, v.horaSalidaVuelo, v.codVuelo
                              FROM reservas r
                              INNER JOIN vuelos v ON r.codVuelo = v.codVuelo
                              WHERE r.codReserva = ? AND r.codUsuario = ? FOR UPDATE");
        $stmt->execute([$codReserva, $codUsuario]);
        $reserva = $stmt->fetch();

        if (!$reserva) {
            $db->rollBack();
            return ['ok' => false, 'mensaje' => 'La reserva no existe o no pertenece al usuario.'];
        }

        if ($reserva['estadoReserva'] === 'cancelada') {
            $db->rollBack();
            return ['ok' => false, 'mensaje' => 'La reserva ya fue cancelada con anterioridad.'];
        }

        // Validar 72 horas antes de la salida
        $fechaHoraVuelo = strtotime($reserva['fechaSalidaVuelo'] . ' ' . $reserva['horaSalidaVuelo']);
        $ahora = time();
        $horasRestantes = ($fechaHoraVuelo - $ahora) / 3600;

        if ($horasRestantes < 72) {
            $db->rollBack();
            return [
                'ok' => false,
                'mensaje' => 'No es posible cancelar la reserva: faltan menos de 72 horas para la salida del vuelo (Regla de Negocio #13).'
            ];
        }

        // Actualizar estado a 'cancelada'
        $stmt = $db->prepare("UPDATE reservas SET estadoReserva = 'cancelada' WHERE codReserva = ?");
        $stmt->execute([$codReserva]);

        // Re-incrementar asiento en vuelo
        $stmt = $db->prepare("UPDATE vuelos SET asientosDisponibles = asientosDisponibles + 1 WHERE codVuelo = ?");
        $stmt->execute([$reserva['codVuelo']]);

        $db->commit();
        return ['ok' => true, 'mensaje' => 'Reserva #' . $codReserva . ' cancelada correctamente. El asiento fue liberado.'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log("Error al cancelar reserva: " . $e->getMessage());
        return ['ok' => false, 'mensaje' => 'Ocurrió un error inesperado al procesar la cancelación.'];
    }
}

// ==========================================
// CEO DE AEROLÍNEA
// ==========================================

function obtenerAerolineaDeCeo(int $codUsuarioCeo): ?array
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT * FROM aerolineas WHERE codUsuarioCeo = ? LIMIT 1");
        $stmt->execute([$codUsuarioCeo]);
        $res = $stmt->fetch();
        return $res ?: null;
    } catch (Throwable $e) {
        error_log("Error al obtener aerolínea de CEO: " . $e->getMessage());
        return null;
    }
}

/** Opciones de orden del listado de vuelos del CEO (clave => [etiqueta, ORDER BY]). */
const ORDENES_VUELOS_CEO = [
    'recientes'     => ['Últimos cargados primero', 'v.codVuelo DESC'],
    'salida_prox'   => ['Fecha de salida (más antigua primero)', 'v.fechaSalidaVuelo ASC, v.horaSalidaVuelo ASC'],
    'salida_lejana' => ['Fecha de salida (más lejana primero)', 'v.fechaSalidaVuelo DESC, v.horaSalidaVuelo DESC'],
    'precio_asc'    => ['Menor precio', 'v.precioVuelo ASC, v.codVuelo DESC'],
    'precio_desc'   => ['Mayor precio', 'v.precioVuelo DESC, v.codVuelo DESC'],
    'reservas_desc' => ['Más reservas', 'reservasRealizadas DESC, v.codVuelo DESC'],
    'asientos_asc'  => ['Menos asientos disponibles', 'v.asientosDisponibles ASC, v.codVuelo DESC'],
    'codigo_asc'    => ['Código (ascendente)', 'v.codVuelo ASC'],
];

/**
 * Arma el WHERE del listado de vuelos del CEO según los filtros:
 * 'buscar' (origen, destino o código), 'estado' (proximos | partidos | todos), 'desde' y 'hasta' (fechas).
 */
function filtrosVuelosCeo(int $codAerolinea, array $filtros): array
{
    $where = ['v.codAerolinea = ?'];
    $params = [$codAerolinea];

    $buscar = trim((string)($filtros['buscar'] ?? ''));
    if ($buscar !== '') {
        $where[] = '(v.origenVuelo LIKE ? OR v.destinoVuelo LIKE ? OR CAST(v.codVuelo AS CHAR) = ?)';
        array_push($params, "%{$buscar}%", "%{$buscar}%", ltrim($buscar, '#'));
    }

    $estado = $filtros['estado'] ?? 'todos';
    if ($estado === 'proximos') {
        $where[] = 'TIMESTAMP(v.fechaSalidaVuelo, v.horaSalidaVuelo) > NOW()';
    } elseif ($estado === 'partidos') {
        $where[] = 'TIMESTAMP(v.fechaSalidaVuelo, v.horaSalidaVuelo) <= NOW()';
    }

    foreach (['desde' => '>=', 'hasta' => '<='] as $clave => $operador) {
        $fecha = (string)($filtros[$clave] ?? '');
        if ($fecha !== '' && DateTime::createFromFormat('!Y-m-d', $fecha)) {
            $where[] = "v.fechaSalidaVuelo {$operador} ?";
            $params[] = $fecha;
        }
    }

    return [implode(' AND ', $where), $params];
}

function contarTotalVuelosPorCeo(int $codUsuarioCeo, array $filtros = []): int
{
    try {
        $aero = obtenerAerolineaDeCeo($codUsuarioCeo);
        if (!$aero) {
            return 0;
        }
        [$where, $params] = filtrosVuelosCeo((int)$aero['codAerolinea'], $filtros);
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT COUNT(*) FROM vuelos v WHERE {$where}");
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log("Error al contar vuelos de CEO: " . $e->getMessage());
        return 0;
    }
}

function obtenerVuelosPorCeo(int $codUsuarioCeo, ?int $limite = null, int $offset = 0, array $filtros = [], string $orden = 'recientes'): array
{
    try {
        $aero = obtenerAerolineaDeCeo($codUsuarioCeo);
        if (!$aero) {
            return [];
        }
        [$where, $params] = filtrosVuelosCeo((int)$aero['codAerolinea'], $filtros);
        $orderBy = (ORDENES_VUELOS_CEO[$orden] ?? ORDENES_VUELOS_CEO['recientes'])[1];

        $db = Database::getConnection();
        $sql = "SELECT v.*, a.nombreAerolinea, a.codigoIATA,
                      (SELECT COUNT(*) FROM reservas r WHERE r.codVuelo = v.codVuelo AND r.estadoReserva != 'cancelada') AS reservasRealizadas
                      FROM vuelos v
                      INNER JOIN aerolineas a ON v.codAerolinea = a.codAerolinea
                      WHERE {$where}
                      ORDER BY {$orderBy}";

        if ($limite !== null && $limite > 0) {
            $sql .= " LIMIT " . (int)$limite . " OFFSET " . (int)$offset;
        }

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener vuelos de CEO: " . $e->getMessage());
        return [];
    }
}

function obtenerPromocionesPorCeo(int $codUsuarioCeo): array
{
    try {
        $aero = obtenerAerolineaDeCeo($codUsuarioCeo);
        if (!$aero) {
            return [];
        }
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT p.*, a.nombreAerolinea
                              FROM promociones p
                              INNER JOIN aerolineas a ON p.codAerolinea = a.codAerolinea
                              WHERE p.codAerolinea = ?
                              ORDER BY p.codPromocion DESC");
        $stmt->execute([$aero['codAerolinea']]);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener promociones de CEO: " . $e->getMessage());
        return [];
    }
}

function obtenerMetricasCeo(int $codUsuarioCeo): array
{
    $aero = obtenerAerolineaDeCeo($codUsuarioCeo);
    if (!$aero) {
        return [
            'aerolinea' => null,
            'totalVuelos' => 0,
            'ventasConfirmadas' => 0,
            'recaudacion' => 0.0,
            'asientosOcupados' => 0,
        ];
    }
    try {
        $db = Database::getConnection();
        $aId = $aero['codAerolinea'];

        $totalVuelos = (int) $db->query("SELECT COUNT(*) FROM vuelos WHERE codAerolinea = $aId")->fetchColumn();

        $stmt = $db->prepare("SELECT COUNT(*) AS totalVentas, COALESCE(SUM(r.precioFinal), 0) AS totalMonto
                              FROM reservas r
                              INNER JOIN vuelos v ON r.codVuelo = v.codVuelo
                              WHERE v.codAerolinea = ? AND r.estadoReserva = 'confirmada'");
        $stmt->execute([$aId]);
        $ventas = $stmt->fetch();

        $stmt = $db->prepare("SELECT COUNT(*) FROM reservas r
                              INNER JOIN vuelos v ON r.codVuelo = v.codVuelo
                              WHERE v.codAerolinea = ? AND r.estadoReserva != 'cancelada'");
        $stmt->execute([$aId]);
        $ocupados = (int) $stmt->fetchColumn();

        return [
            'aerolinea' => $aero,
            'totalVuelos' => $totalVuelos,
            'ventasConfirmadas' => (int) ($ventas['totalVentas'] ?? 0),
            'recaudacion' => (float) ($ventas['totalMonto'] ?? 0),
            'asientosOcupados' => $ocupados,
        ];
    } catch (Throwable $e) {
        error_log("Error al calcular métricas CEO: " . $e->getMessage());
        return ['aerolinea' => $aero, 'totalVuelos' => 0, 'ventasConfirmadas' => 0, 'recaudacion' => 0.0, 'asientosOcupados' => 0];
    }
}

// ==========================================
// ADMINISTRADOR
// ==========================================

function obtenerMetricasAdmin(): array
{
    try {
        $db = Database::getConnection();
        $totalAerolineas = (int) $db->query("SELECT COUNT(*) FROM aerolineas")->fetchColumn();
        $totalVuelos = (int) $db->query("SELECT COUNT(*) FROM vuelos")->fetchColumn();
        $totalUsuarios = (int) $db->query("SELECT COUNT(*) FROM usuarios")->fetchColumn();
        $promosPendientes = (int) $db->query("SELECT COUNT(*) FROM promociones WHERE estadoPromocion = 'pendiente'")->fetchColumn();

        $ventas = $db->query("SELECT COUNT(*) AS cant, COALESCE(SUM(precioFinal), 0) AS total FROM reservas WHERE estadoReserva = 'confirmada'")->fetch();

        return [
            'totalAerolineas'   => $totalAerolineas,
            'totalVuelos'       => $totalVuelos,
            'totalUsuarios'     => $totalUsuarios,
            'promosPendientes'  => $promosPendientes,
            'ventasConfirmadas' => (int) ($ventas['cant'] ?? 0),
            'totalRecaudado'    => (float) ($ventas['total'] ?? 0),
        ];
    } catch (Throwable $e) {
        error_log("Error al obtener métricas Admin: " . $e->getMessage());
        return [
            'totalAerolineas'   => 0,
            'totalVuelos'       => 0,
            'totalUsuarios'     => 0,
            'promosPendientes'  => 0,
            'ventasConfirmadas' => 0,
            'totalRecaudado'    => 0.0,
        ];
    }
}

function obtenerVentasPorAerolinea(): array
{
    try {
        $db = Database::getConnection();
        $sql = "SELECT a.codAerolinea, a.nombreAerolinea, a.codigoIATA,
                       COUNT(r.codReserva) AS totalReservas,
                       SUM(CASE WHEN r.estadoReserva = 'confirmada' THEN 1 ELSE 0 END) AS confirmadas,
                       COALESCE(SUM(CASE WHEN r.estadoReserva = 'confirmada' THEN r.precioFinal ELSE 0 END), 0) AS totalRecaudado
                FROM aerolineas a
                LEFT JOIN vuelos v ON a.codAerolinea = v.codAerolinea
                LEFT JOIN reservas r ON v.codVuelo = r.codVuelo
                GROUP BY a.codAerolinea, a.nombreAerolinea, a.codigoIATA
                ORDER BY totalRecaudado DESC";
        return $db->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener ventas por aerolínea: " . $e->getMessage());
        return [];
    }
}

function obtenerTopVuelosReservados(int $limite = 5): array
{
    try {
        $db = Database::getConnection();
        $sql = "SELECT v.codVuelo, v.origenVuelo, v.destinoVuelo, v.fechaSalidaVuelo, v.precioVuelo,
                       a.nombreAerolinea, a.codigoIATA,
                       COUNT(r.codReserva) AS totalReservas,
                       SUM(CASE WHEN r.estadoReserva = 'confirmada' THEN 1 ELSE 0 END) AS confirmadas,
                       COALESCE(SUM(CASE WHEN r.estadoReserva = 'confirmada' THEN r.precioFinal ELSE 0 END), 0) AS totalRecaudado
                FROM vuelos v
                INNER JOIN aerolineas a ON v.codAerolinea = a.codAerolinea
                LEFT JOIN reservas r ON v.codVuelo = r.codVuelo
                GROUP BY v.codVuelo, v.origenVuelo, v.destinoVuelo, v.fechaSalidaVuelo, v.precioVuelo, a.nombreAerolinea, a.codigoIATA
                ORDER BY totalReservas DESC
                LIMIT $limite";
        return $db->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener top vuelos: " . $e->getMessage());
        return [];
    }
}

function obtenerDistribucionUsuarios(): array
{
    try {
        $db = Database::getConnection();
        $sql = "SELECT tipoUsuario, COUNT(*) AS cantidad FROM usuarios GROUP BY tipoUsuario";
        return $db->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener distribución de usuarios: " . $e->getMessage());
        return [];
    }
}

// ==========================================
// MUTACIONES Y OPERACIONES CRUD
// ==========================================

// ==========================================
// VALIDACIÓN DE CORREO DEL REGISTRO
// ==========================================

const HORAS_VALIDEZ_TOKEN_VALIDACION = 24;

/** Token aleatorio que viaja en el enlace del correo (en la BD se guarda solo su hash). */
function generarTokenValidacion(): string
{
    return bin2hex(random_bytes(32));
}

function hashTokenValidacion(string $token): string
{
    return hash('sha256', $token);
}

/**
 * Valida el registro de un Usuario/Cliente a partir del token recibido por correo.
 * Devuelve ['ok' => bool, 'motivo' => 'validado'|'invalido'|'expirado', 'email' => ?string].
 */
function validarEmailConToken(string $token): array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return ['ok' => false, 'motivo' => 'invalido', 'email' => null];
    }

    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT codUsuario, emailUsuario, tokenExpiracion FROM usuarios
                              WHERE tokenValidacion = ? AND emailValidado = 0 LIMIT 1");
        $stmt->execute([hashTokenValidacion($token)]);
        $usuario = $stmt->fetch();

        if (!$usuario) {
            return ['ok' => false, 'motivo' => 'invalido', 'email' => null];
        }

        if (!empty($usuario['tokenExpiracion']) && strtotime($usuario['tokenExpiracion']) < time()) {
            return ['ok' => false, 'motivo' => 'expirado', 'email' => $usuario['emailUsuario']];
        }

        $upd = $db->prepare("UPDATE usuarios SET emailValidado = 1, tokenValidacion = NULL, tokenExpiracion = NULL
                             WHERE codUsuario = ?");
        $upd->execute([$usuario['codUsuario']]);

        return ['ok' => true, 'motivo' => 'validado', 'email' => $usuario['emailUsuario']];
    } catch (Throwable $e) {
        error_log("Error al validar correo: " . $e->getMessage());
        return ['ok' => false, 'motivo' => 'invalido', 'email' => null];
    }
}

/**
 * Genera un nuevo enlace de validación para un Usuario/Cliente que todavía no validó su correo.
 * Devuelve ['nombre' => ..., 'token' => ...] o null si no corresponde reenviar.
 */
function renovarTokenValidacion(string $email): ?array
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT codUsuario, nombreUsuario FROM usuarios
                              WHERE emailUsuario = ? AND tipoUsuario = 'usuario' AND emailValidado = 0 LIMIT 1");
        $stmt->execute([$email]);
        $usuario = $stmt->fetch();
        if (!$usuario) {
            return null;
        }

        $token = generarTokenValidacion();
        $upd = $db->prepare("UPDATE usuarios SET tokenValidacion = ?, tokenExpiracion = ? WHERE codUsuario = ?");
        $upd->execute([
            hashTokenValidacion($token),
            date('Y-m-d H:i:s', time() + HORAS_VALIDEZ_TOKEN_VALIDACION * 3600),
            $usuario['codUsuario'],
        ]);

        return ['nombre' => $usuario['nombreUsuario'], 'token' => $token];
    } catch (Throwable $e) {
        error_log("Error al renovar token de validación: " . $e->getMessage());
        return null;
    }
}


const HORAS_VALIDEZ_TOKEN_RECUPERACION = 2;

/**
 * Genera y guarda un token de recuperación.
 * En la base de datos se almacena únicamente su hash.
 */
function crearTokenRecuperacion(string $email): ?array
{
    try {
        $db = Database::getConnection();

        $stmt = $db->prepare("
            SELECT codUsuario, nombreUsuario
            FROM usuarios
            WHERE emailUsuario = ? AND emailValidado = 1
            LIMIT 1
        ");
        $stmt->execute([$email]);
        $usuario = $stmt->fetch();

        if (!$usuario) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $expiracion = date(
            'Y-m-d H:i:s',
            time() + HORAS_VALIDEZ_TOKEN_RECUPERACION * 3600
        );

        $upd = $db->prepare("
            UPDATE usuarios
            SET tokenRecuperacion = ?, tokenRecuperacionExpiracion = ?
            WHERE codUsuario = ?
        ");

        $upd->execute([
            $hash,
            $expiracion,
            $usuario['codUsuario']
        ]);

        return [
            'nombre' => $usuario['nombreUsuario'],
            'token' => $token
        ];

    } catch (Throwable $e) {
        error_log("Error al crear token de recuperación: " . $e->getMessage());
        return null;
    }
}

/**
 * Comprueba que el token exista y siga vigente.
 */
function tokenRecuperacionEsValido(string $token): bool
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return false;
    }

    try {
        $db = Database::getConnection();

        $stmt = $db->prepare("
            SELECT codUsuario
            FROM usuarios
            WHERE tokenRecuperacion = ?
              AND tokenRecuperacionExpiracion >= NOW()
            LIMIT 1
        ");

        $stmt->execute([hash('sha256', $token)]);

        return (bool) $stmt->fetch();

    } catch (Throwable $e) {
        error_log("Error al verificar token de recuperación: " . $e->getMessage());
        return false;
    }
}

/**
 * Actualiza la contraseña y consume el token.
 */
function restablecerClaveConToken(string $token, string $clave): bool
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return false;
    }

    try {
        $db = Database::getConnection();
        $hash = password_hash($clave, PASSWORD_BCRYPT);

        $stmt = $db->prepare("
            UPDATE usuarios
            SET claveUsuario = ?,
                tokenRecuperacion = NULL,
                tokenRecuperacionExpiracion = NULL
            WHERE tokenRecuperacion = ?
              AND tokenRecuperacionExpiracion >= NOW()
        ");

        $stmt->execute([
            $hash,
            hash('sha256', $token)
        ]);

        return $stmt->rowCount() === 1;

    } catch (Throwable $e) {
        error_log("Error al restablecer contraseña: " . $e->getMessage());
        return false;
    }
}


function registrarUsuario(string $nombre, string $email, string $clave, string $telefono = '', string $tipoUsuario = 'usuario'): array
{
    if (strlen($clave) < 6) {
        return [
            'ok' => false,
            'mensaje' => 'La contraseña debe tener al menos 8 caracteres.'
        ];
    }
    if (!in_array($tipoUsuario, ['usuario', 'ceo de aerolínea'], true)) {
        return [
            'ok' => false,
            'mensaje' => 'El tipo de usuario seleccionado no es válido.'
        ];
    }

    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT codUsuario FROM usuarios WHERE emailUsuario = ? LIMIT 1");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            return ['ok' => false, 'mensaje' => 'El correo electrónico ya se encuentra registrado.'];
        }

        $esCeo = $tipoUsuario === 'ceo de aerolínea';
        $estado = $esCeo ? 'pendiente' : 'activo';
        $hash = password_hash($clave, PASSWORD_BCRYPT);

        // El CEO lo valida el Administrador; el Usuario/Cliente valida su correo con un enlace.
        $tokenValidacion = $esCeo ? null : generarTokenValidacion();
        $emailValidado = $esCeo ? 1 : 0;

        $stmt = $db->prepare("INSERT INTO usuarios (nombreUsuario, claveUsuario, tipoUsuario, emailUsuario, telefonoUsuario, estadoUsuario, emailValidado, tokenValidacion, tokenExpiracion, fechaCreacion)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([
            $nombre, $hash, $tipoUsuario, $email, $telefono, $estado, $emailValidado,
            $tokenValidacion ? hashTokenValidacion($tokenValidacion) : null,
            $tokenValidacion ? date('Y-m-d H:i:s', time() + HORAS_VALIDEZ_TOKEN_VALIDACION * 3600) : null,
        ]);
        $id = (int)$db->lastInsertId();

        return [
            'ok' => true,
            'mensaje' => $esCeo
                ? '¡Solicitud enviada con éxito! Un administrador debe aprobar tu cuenta de CEO antes de que puedas ingresar.'
                : '¡Cuenta creada con éxito! Te enviamos un correo a ' . $email . ' con un enlace para validar tu registro. Tenés que validarlo antes de iniciar sesión.',
            'tokenValidacion' => $tokenValidacion,
            'usuario' => [
                'codUsuario' => $id,
                'nombreUsuario' => $nombre,
                'emailUsuario' => $email,
                'tipoUsuario' => $tipoUsuario,
                'telefonoUsuario' => $telefono,
                'estadoUsuario' => $estado
            ]
        ];
    } catch (Throwable $e) {
        error_log("Error al registrar usuario: " . $e->getMessage());
        return ['ok' => false, 'mensaje' => 'No se pudo crear la cuenta en este momento. Verificá los datos ingresados e intentá nuevamente.'];
    }
}

function actualizarPerfilUsuario(int $id, string $nombre, string $email, string $telefono, ?string $nuevaClave = null): array
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT codUsuario FROM usuarios WHERE emailUsuario = ? AND codUsuario != ? LIMIT 1");
        $stmt->execute([$email, $id]);
        if ($stmt->fetch()) {
            return ['ok' => false, 'mensaje' => 'El correo electrónico ya pertenece a otra cuenta.'];
        }

        if (!empty($nuevaClave)) {
            $hash = password_hash($nuevaClave, PASSWORD_BCRYPT);
            $stmt = $db->prepare("UPDATE usuarios SET nombreUsuario = ?, emailUsuario = ?, telefonoUsuario = ?, claveUsuario = ? WHERE codUsuario = ?");
            $stmt->execute([$nombre, $email, $telefono, $hash, $id]);
        } else {
            $stmt = $db->prepare("UPDATE usuarios SET nombreUsuario = ?, emailUsuario = ?, telefonoUsuario = ? WHERE codUsuario = ?");
            $stmt->execute([$nombre, $email, $telefono, $id]);
        }

        return ['ok' => true, 'mensaje' => 'Perfil actualizado correctamente.'];
    } catch (Throwable $e) {
        error_log("Error al actualizar perfil: " . $e->getMessage());
        return ['ok' => false, 'mensaje' => 'No se pudo actualizar el perfil.'];
    }
}

function crearAerolinea(string $nombre, string $iata, string $pais, ?int $ceoId, string $desc): bool
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("INSERT INTO aerolineas (nombreAerolinea, codigoIATA, codPais, codUsuarioCeo, descripcionAerolinea) VALUES (?, ?, ?, ?, ?)");
        return $stmt->execute([$nombre, strtoupper($iata), strtoupper($pais), $ceoId ?: null, $desc]);
    } catch (Throwable $e) {
        error_log("Error al crear aerolínea: " . $e->getMessage());
        return false;
    }
}

function modificarAerolinea(int $id, string $nombre, string $iata, string $pais, ?int $ceoId, string $desc): bool
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("UPDATE aerolineas SET nombreAerolinea = ?, codigoIATA = ?, codPais = ?, codUsuarioCeo = ?, descripcionAerolinea = ? WHERE codAerolinea = ?");
        return $stmt->execute([$nombre, strtoupper($iata), strtoupper($pais), $ceoId ?: null, $desc, $id]);
    } catch (Throwable $e) {
        error_log("Error al modificar aerolínea: " . $e->getMessage());
        return false;
    }
}

function eliminarAerolinea(int $id): array
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT COUNT(*) FROM vuelos WHERE codAerolinea = ?");
        $stmt->execute([$id]);
        if ((int)$stmt->fetchColumn() > 0) {
            return ['ok' => false, 'mensaje' => 'No se puede eliminar la aerolínea porque posee vuelos programados.'];
        }

        $stmt = $db->prepare("DELETE FROM aerolineas WHERE codAerolinea = ?");
        $stmt->execute([$id]);
        return ['ok' => true, 'mensaje' => 'Aerolínea eliminada correctamente.'];
    } catch (Throwable $e) {
        error_log("Error al eliminar aerolínea: " . $e->getMessage());
        return ['ok' => false, 'mensaje' => 'No se pudo eliminar la aerolínea en este momento. Intentá nuevamente más tarde.'];
    }
}


function crearVuelo(
    int $aerolineaId,
    string $origen,
    string $destino,
    string $fecha,
    string $hora,
    float $precio,
    int $asientos,
    int $codUsuarioCeo
): bool {
    try {
        $db = Database::getConnection();


        $origen = trim($origen);
        $destino = trim($destino);

        $error = primerError(
            errCiudad($origen, 'El origen'),
            errCiudad($destino, 'El destino'),
            mb_strtolower($origen) === mb_strtolower($destino)
                ? 'El origen y el destino no pueden ser iguales.'
                : null,
            errNumero((string)$precio, 'El precio', 1000, 10000000),
            errNumero((string)$asientos, 'La cantidad de asientos', 1, 500, true),
            errFecha($fecha, 'la fecha de salida'),
            errHora($hora)
        );

        if ($error !== null) {
            error_log("Vuelo rechazado por validación: " . $error);
            return false;
        }

        if (!fechaHoraVueloEsFutura($fecha, $hora)) {
            error_log("Vuelo rechazado: fecha y hora no futuras.");
            return false;
        }

        $stmt = $db->prepare("
            INSERT INTO vuelos (
                codAerolinea, origenVuelo, destinoVuelo,
                fechaSalidaVuelo, horaSalidaVuelo,
                precioVuelo, asientosDisponibles
            )
            SELECT codAerolinea, ?, ?, ?, ?, ?, ?
            FROM aerolineas
            WHERE codAerolinea = ?
              AND codUsuarioCeo = ?
        ");

        $stmt->execute([
            $origen, $destino, $fecha, $hora,
            $precio, $asientos, $aerolineaId, $codUsuarioCeo
        ]);

        return $stmt->rowCount() > 0;

    } catch (Throwable $e) {
        error_log("Error al crear vuelo: " . $e->getMessage());
        return false;
    }
}

function modificarVuelo(
    int $id,
    string $origen,
    string $destino,
    string $fecha,
    string $hora,
    float $precio,
    int $asientos,
    int $codUsuarioCeo
): bool {
    try {
        $db = Database::getConnection();

        $origen = trim($origen);
        $destino = trim($destino);

        $error = primerError(
            errCiudad($origen, 'El origen'),
            errCiudad($destino, 'El destino'),
            mb_strtolower($origen) === mb_strtolower($destino)
                ? 'El origen y el destino no pueden ser iguales.'
                : null,
            errNumero((string)$precio, 'El precio', 1000, 10000000),
            errNumero((string)$asientos, 'La cantidad de asientos', 1, 500, true),
            errFecha($fecha, 'la fecha de salida'),
            errHora($hora)
        );

        if ($error !== null) {
            error_log("Modificación de vuelo rechazada: " . $error);
            return false;
        }

        if (!fechaHoraVueloEsFutura($fecha, $hora)) {
            error_log("Modificación de vuelo rechazada: fecha y hora no futuras.");
            return false;
        }

        $stmt = $db->prepare("
            UPDATE vuelos v
            INNER JOIN aerolineas a
                ON v.codAerolinea = a.codAerolinea
            SET
                v.origenVuelo = ?,
                v.destinoVuelo = ?,
                v.fechaSalidaVuelo = ?,
                v.horaSalidaVuelo = ?,
                v.precioVuelo = ?,
                v.asientosDisponibles = ?
            WHERE v.codVuelo = ?
              AND a.codUsuarioCeo = ?
        ");

        $stmt->execute([
            $origen, $destino, $fecha, $hora,
            $precio, $asientos, $id, $codUsuarioCeo
        ]);

        return $stmt->rowCount() > 0;

    } catch (Throwable $e) {
        error_log("Error al modificar vuelo: " . $e->getMessage());
        return false;
    }
}

function eliminarVuelo(int $id, int $codUsuarioCeo): array
{
    try {
        $db = Database::getConnection();

        // Primero comprobamos que el vuelo pertenezca al CEO.
        $stmt = $db->prepare("
            SELECT v.codVuelo
            FROM vuelos v
            INNER JOIN aerolineas a
                ON v.codAerolinea = a.codAerolinea
            WHERE v.codVuelo = ?
              AND a.codUsuarioCeo = ?
            LIMIT 1
        ");

        $stmt->execute([$id, $codUsuarioCeo]);

        if (!$stmt->fetch()) {
            return [
                'ok' => false,
                'mensaje' => 'No tenés permiso para eliminar este vuelo.'
            ];
        }

        // Conservamos la restricción de reservas activas.
        $stmt = $db->prepare("
            SELECT COUNT(*)
            FROM reservas
            WHERE codVuelo = ?
              AND estadoReserva != 'cancelada'
        ");

        $stmt->execute([$id]);

        if ((int)$stmt->fetchColumn() > 0) {
            return [
                'ok' => false,
                'mensaje' => 'No es posible eliminar el vuelo porque tiene reservas activas o pendientes asociadas.'
            ];
        }

        // La eliminación vuelve a comprobar la propiedad del vuelo.
        $stmt = $db->prepare("
            DELETE v
            FROM vuelos v
            INNER JOIN aerolineas a
                ON v.codAerolinea = a.codAerolinea
            WHERE v.codVuelo = ?
              AND a.codUsuarioCeo = ?
        ");

        $stmt->execute([$id, $codUsuarioCeo]);

        if ($stmt->rowCount() === 0) {
            return [
                'ok' => false,
                'mensaje' => 'No se pudo eliminar el vuelo.'
            ];
        }

        return [
            'ok' => true,
            'mensaje' => 'Vuelo eliminado correctamente del sistema.'
        ];

    } catch (Throwable $e) {
        error_log("Error al eliminar vuelo: " . $e->getMessage());

        return [
            'ok' => false,
            'mensaje' => 'No se pudo eliminar el vuelo en este momento. Intentá nuevamente más tarde.'
        ];
    }
}

function crearPromocion(
    int $aerolineaId,
    string $desc,
    float $descuento,
    ?string $inicio,
    ?string $fin,
    int $codUsuarioCeo
): bool {
    try {
        $db = Database::getConnection();

        $stmt = $db->prepare("
            INSERT INTO promociones (
                codAerolinea,
                descripcionPromocion,
                descuentoPromocion,
                estadoPromocion,
                fechaInicio,
                fechaFin
            )
            SELECT
                codAerolinea, ?, ?, 'pendiente', ?, ?
            FROM aerolineas
            WHERE codAerolinea = ?
              AND codUsuarioCeo = ?
        ");

        $stmt->execute([
            $desc,
            $descuento,
            $inicio,
            $fin,
            $aerolineaId,
            $codUsuarioCeo
        ]);

        return $stmt->rowCount() > 0;

    } catch (Throwable $e) {
        error_log("Error al crear promoción: " . $e->getMessage());
        return false;
    }
}

function eliminarPromocion(int $id, int $codUsuarioCeo): bool
{
    try {
        $db = Database::getConnection();

        $stmt = $db->prepare("
            DELETE p
            FROM promociones p
            INNER JOIN aerolineas a
                ON p.codAerolinea = a.codAerolinea
            WHERE p.codPromocion = ?
              AND a.codUsuarioCeo = ?
        ");

        $stmt->execute([$id, $codUsuarioCeo]);

        return $stmt->rowCount() > 0;

    } catch (Throwable $e) {
        error_log("Error al eliminar promoción: " . $e->getMessage());
        return false;
    }
}

function cambiarEstadoPromocion(int $id, string $nuevoEstado): bool
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("UPDATE promociones SET estadoPromocion = ? WHERE codPromocion = ?");
        return $stmt->execute([$nuevoEstado, $id]);
    } catch (Throwable $e) {
        error_log("Error al cambiar estado de promoción: " . $e->getMessage());
        return false;
    }
}

function crearNovedad(int $adminId, string $texto, string $fechaPub, string $fechaExp): bool
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("INSERT INTO novedades (codUsuarioAdmin, textoNovedad, fechaPublicacionNovedad, fechaExpiracionNovedad)
                              VALUES (?, ?, ?, ?)");
        return $stmt->execute([$adminId, $texto, $fechaPub, $fechaExp]);
    } catch (Throwable $e) {
        error_log("Error al crear novedad: " . $e->getMessage());
        return false;
    }
}

function modificarNovedad(int $id, string $texto, string $fechaPub, string $fechaExp): bool
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("UPDATE novedades SET textoNovedad = ?, fechaPublicacionNovedad = ?, fechaExpiracionNovedad = ? WHERE codNovedad = ?");
        return $stmt->execute([$texto, $fechaPub, $fechaExp, $id]);
    } catch (Throwable $e) {
        error_log("Error al modificar novedad: " . $e->getMessage());
        return false;
    }
}

function eliminarNovedad(int $id): bool
{
    try {
        $db = Database::getConnection();
        $stmt = $db->prepare("DELETE FROM novedades WHERE codNovedad = ?");
        return $stmt->execute([$id]);
    } catch (Throwable $e) {
        error_log("Error al eliminar novedad: " . $e->getMessage());
        return false;
    }
}

function cambiarEstadoUsuario(int $id, string $nuevoEstado, ?string $tipoUsuario = null): bool
{
    try {
        $db = Database::getConnection();
        if ($tipoUsuario) {
            $stmt = $db->prepare("UPDATE usuarios SET estadoUsuario = ?, tipoUsuario = ? WHERE codUsuario = ?");
            return $stmt->execute([$nuevoEstado, $tipoUsuario, $id]);
        }
        $stmt = $db->prepare("UPDATE usuarios SET estadoUsuario = ? WHERE codUsuario = ?");
        return $stmt->execute([$nuevoEstado, $id]);
    } catch (Throwable $e) {
        error_log("Error al cambiar estado de usuario: " . $e->getMessage());
        return false;
    }
}

function contarTotalUsuarios(): int
{
    try {
        $db = Database::getConnection();
        return (int)$db->query("SELECT COUNT(*) FROM usuarios")->fetchColumn();
    } catch (Throwable $e) {
        error_log("Error al contar usuarios: " . $e->getMessage());
        return 0;
    }
}

function obtenerUsuariosPaginados(int $limite = 10, int $offset = 0): array
{
    try {
        $db = Database::getConnection();
        $sql = "SELECT * FROM usuarios ORDER BY codUsuario ASC LIMIT " . (int)$limite . " OFFSET " . (int)$offset;
        return $db->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log("Error al obtener usuarios paginados: " . $e->getMessage());
        return [];
    }
}


