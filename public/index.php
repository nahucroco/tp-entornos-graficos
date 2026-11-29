<?php
declare(strict_types=1);
session_start();

require_once __DIR__ . '/../app/helpers/auth.php';
require_once __DIR__ . '/../app/helpers/datos.php';
require_once __DIR__ . '/../app/helpers/mailer.php';
require_once __DIR__ . '/../app/helpers/validacion.php';

// Reservas impagas: se cancelan solas a las 72 hs de realizadas (o si el vuelo ya partió).
expirarReservasVencidasGlobal();

if (isset($_GET['salir'])) {
    cerrarSesion();
    header('Location: index.php');
    exit;
}

// ==========================================
// PROCESAMIENTO DE FORMULARIOS (POST)
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tokenCsrf = $_POST['csrf_token'] ?? null;
    if (!validarTokenCsrf($tokenCsrf)) {
        $_SESSION['mensaje'] = 'La sesión del formulario expiró o el token de seguridad es inválido (Protección CSRF activa). Por favor, intentá nuevamente.';
        $_SESSION['tipo_mensaje'] = 'danger';
        header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'index.php'));
        exit;
    }

    $accion = $_POST['accion'] ?? '';

    switch ($accion) {
        // --- AUTENTICACIÓN Y CUENTAS ---
        case 'login_credenciales':
            $email = trim($_POST['email'] ?? '');
            $clave = (string)($_POST['clave'] ?? '');
            $user = autenticarUsuario($email, $clave);

            if ($user) {
                if ($user['estadoUsuario'] !== 'activo') {
                    $_SESSION['mensaje'] = $user['estadoUsuario'] === 'pendiente'
                        ? 'Tu solicitud de cuenta está pendiente de aprobación.'
                        : 'Tu cuenta ha sido suspendida por el administrador.';
                    $_SESSION['tipo_mensaje'] = 'danger';
                    header('Location: index.php?pagina=login');
                    exit;
                }

                if ($user['tipoUsuario'] === 'usuario' && (int)$user['emailValidado'] !== 1) {
                    $_SESSION['mensaje'] = 'Todavía no validaste tu registro. Revisá tu casilla de correo (y la carpeta de spam) y hacé clic en el enlace que te enviamos.';
                    $_SESSION['tipo_mensaje'] = 'warning';
                    $_SESSION['email_sin_validar'] = $user['emailUsuario'];
                    header('Location: index.php?pagina=login');
                    exit;
                }

                iniciarSesionUsuario($user);
                $_SESSION['mensaje'] = '¡Bienvenido/a de nuevo, ' . htmlspecialchars($user['nombreUsuario']) . '!';
                $_SESSION['tipo_mensaje'] = 'success';

                if ($user['tipoUsuario'] === 'administrador') {
                    header('Location: index.php?pagina=admin_panel');
                } elseif ($user['tipoUsuario'] === 'ceo de aerolínea') {
                    header('Location: index.php?pagina=ceo_panel');
                } else {
                    $destino = 'index.php?pagina=reservas';
                    $volver = (string)($_POST['volver'] ?? '');

                    if ($volver === 'reservar') {
                        $vueloId = filter_var($_POST['vuelo_id'] ?? null, FILTER_VALIDATE_INT);
                        if ($vueloId && obtenerVueloPorId((int)$vueloId)) {
                            $destino = 'index.php?pagina=reservar&vuelo=' . $vueloId;
                        }
                    } elseif (in_array($volver, ['reservas', 'historial'], true)) {
                        $destino = 'index.php?pagina=' . $volver;
                    }

                    header('Location: ' . $destino);
                }
                exit;
            } else {
                $_SESSION['mensaje'] = 'Credenciales inválidas. Verificá tu correo y contraseña.';
                $_SESSION['tipo_mensaje'] = 'danger';
                header('Location: index.php?pagina=login');
                exit;
            }

        case 'registro_usuario':
            $nombre = trim($_POST['nombre'] ?? '') . ' ' . trim($_POST['apellido'] ?? '');
            $nombre = trim($nombre);
            $email = trim($_POST['email'] ?? '');
            $clave = (string)($_POST['clave'] ?? '');
            $confirmar = (string)($_POST['clave_confirm'] ?? '');
            $telefono = trim($_POST['telefono'] ?? '');
            $fechaNacimiento = trim($_POST['fecha_nacimiento'] ?? '');
            $tipoUsuario = (string)($_POST['tipo_usuario'] ?? 'usuario');

            if (!in_array($tipoUsuario, ['usuario', 'ceo de aerolínea'], true)) {
                $tipoUsuario = 'usuario';
            }

            if (empty($nombre) || empty($email) || empty($clave) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $_SESSION['mensaje'] = 'Por favor, completá todos los campos requeridos.';
                $_SESSION['tipo_mensaje'] = 'warning';
                header('Location: index.php?pagina=registro');
                exit;
            }

            rechazarSiHayError(primerError(
                errNombrePersona(trim($_POST['nombre'] ?? ''), 'El nombre'),
                errNombrePersona(trim($_POST['apellido'] ?? ''), 'El apellido'),
                errDocumento(trim($_POST['dni'] ?? '')),
                errTelefono($telefono),
                errTelefono(trim($_POST['telefono_fijo'] ?? ''), false),
                errTexto(trim($_POST['direccion'] ?? ''), 'La dirección', 0, 150),
                errEmail($email),
                errClave($clave)
            ), 'index.php?pagina=registro');

            if ($fechaNacimiento !== '' && !fechaNacimientoEsValida($fechaNacimiento)) {
                $_SESSION['mensaje'] = 'La fecha de nacimiento debe ser una fecha válida, no futura y de hasta 120 años de antigüedad.';
                $_SESSION['tipo_mensaje'] = 'warning';
                header('Location: index.php?pagina=registro');
                exit;
            }

            if (mb_strlen($telefono) > 20) {
                $_SESSION['mensaje'] = 'El teléfono no puede superar los 20 caracteres. Usá solo el código de área y número de contacto.';
                $_SESSION['tipo_mensaje'] = 'warning';
                header('Location: index.php?pagina=registro');
                exit;
            }

            if ($clave !== $confirmar) {
                $_SESSION['mensaje'] = 'Las contraseñas no coinciden. Por favor, verificálas.';
                $_SESSION['tipo_mensaje'] = 'danger';
                header('Location: index.php?pagina=registro');
                exit;
            }

            $res = registrarUsuario($nombre, $email, $clave, $telefono, $tipoUsuario);
            if ($res['ok']) {
                if (!empty($res['tokenValidacion'])) {
                    enviarMailValidacionRegistro($email, $nombre, $res['tokenValidacion']);
                    guardarEnlaceValidacionDemo($res['tokenValidacion']);
                } else {
                    enviarMailBienvenida($email, $nombre);
                }
                $_SESSION['mensaje'] = $res['mensaje'];
                $_SESSION['tipo_mensaje'] = 'success';
                header('Location: index.php?pagina=login');
                exit;
            } else {
                $_SESSION['mensaje'] = $res['mensaje'];
                $_SESSION['tipo_mensaje'] = 'danger';
                header('Location: index.php?pagina=registro');
                exit;
            }

        case 'reenviar_validacion':
            $email = trim($_POST['email'] ?? '');
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $renovado = renovarTokenValidacion($email);
                if ($renovado) {
                    enviarMailValidacionRegistro($email, $renovado['nombre'], $renovado['token']);
                    guardarEnlaceValidacionDemo($renovado['token']);
                }
            }
            // Mensaje genérico: no revela si el correo existe o si ya estaba validado.
            $_SESSION['mensaje'] = 'Si tu cuenta está pendiente de validación, te enviamos un nuevo enlace a tu correo. Recordá que vence en ' . HORAS_VALIDEZ_TOKEN_VALIDACION . ' horas.';
            $_SESSION['tipo_mensaje'] = 'info';
            header('Location: index.php?pagina=login');
            exit;

        
case 'recuperar_clave':
    $email = trim($_POST['email'] ?? '');

    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $recuperacion = crearTokenRecuperacion($email);

        if ($recuperacion) {
            $enviado = enviarMailRecuperacionClave(
                $email,
                $recuperacion['token']
            );

            if (!$enviado) {
                error_log("No se pudo enviar el correo de recuperación a: " . $email);
            }
        }
    }

    $_SESSION['mensaje'] = 'Si el correo electrónico existe en nuestra base de datos, recibirás un enlace de recuperación a la brevedad.';
    $_SESSION['tipo_mensaje'] = 'info';
    header('Location: index.php?pagina=login');
    exit;
        case 'restablecer_clave':
    $token = (string)($_POST['token'] ?? '');
    $clave = (string)($_POST['clave'] ?? '');
    $confirmar = (string)($_POST['confirmar'] ?? '');

    $errorClave = errClave($clave);

    if ($errorClave !== null) {
        $_SESSION['mensaje'] = $errorClave;
        $_SESSION['tipo_mensaje'] = 'warning';
        header('Location: index.php?pagina=restablecer_clave&token=' . urlencode($token));
        exit;
    }

    if ($clave !== $confirmar) {
        $_SESSION['mensaje'] = 'Las contraseñas no coinciden.';
        $_SESSION['tipo_mensaje'] = 'warning';
        header('Location: index.php?pagina=restablecer_clave&token=' . urlencode($token));
        exit;
    }

    if (restablecerClaveConToken($token, $clave)) {
    $_SESSION['mensaje'] = '¡Tu contraseña fue actualizada correctamente! Ya podés iniciar sesión.';
    $_SESSION['tipo_mensaje'] = 'success';
    header('Location: index.php?pagina=login');
    exit;
}

$_SESSION['mensaje'] = 'El enlace de recuperación es inválido o venció. Solicitá uno nuevo.';
$_SESSION['tipo_mensaje'] = 'warning';
header('Location: index.php?pagina=recuperar_clave');
exit;


        case 'actualizar_perfil':
            if (!usuarioLogueado()) {
                header('Location: index.php?pagina=login');
                exit;
            }
            $user = obtenerUsuario();
            $nombre = trim($_POST['nombre'] ?? '');
            $telefono = trim($_POST['telefono'] ?? '');

            if (($errorPerfil = primerError(errNombrePersona($nombre), errTelefono($telefono, false))) !== null) {
                $_SESSION['mensaje'] = $errorPerfil;
                $_SESSION['tipo_mensaje'] = 'warning';
            } else {
                $res = actualizarPerfilUsuario((int)$user['id'], $nombre, $user['email'], $telefono);
                if ($res['ok']) {
                    $_SESSION['usuario']['nombre'] = $nombre;
                    $_SESSION['usuario']['telefono'] = $telefono;
                    $_SESSION['mensaje'] = $res['mensaje'];
                    $_SESSION['tipo_mensaje'] = 'success';
                } else {
                    $_SESSION['mensaje'] = $res['mensaje'];
                    $_SESSION['tipo_mensaje'] = 'danger';
                }
            }
            header('Location: index.php?pagina=perfil');
            exit;

        // --- RESERVAS Y PAGOS ---
        case 'crear_reserva':
            if (!usuarioLogueado()) {
                $_SESSION['mensaje'] = 'Debés iniciar sesión para reservar tu vuelo.';
                $_SESSION['tipo_mensaje'] = 'warning';
                header('Location: index.php?pagina=login');
                exit;
            }
            $user = obtenerUsuario();
            $vueloId = (int)($_POST['vuelo_id'] ?? 0);
            $promoId = !empty($_POST['promocion_id']) ? (int)$_POST['promocion_id'] : null;

            $vuelo = obtenerVueloPorId($vueloId);
            if (!$vuelo) {
                $_SESSION['mensaje'] = 'El vuelo seleccionado no existe o no se encuentra disponible.';
                $_SESSION['tipo_mensaje'] = 'danger';
                header('Location: index.php?pagina=vuelos');
                exit;
            }

            if (!fechaHoraVueloEsFutura($vuelo['fechaSalidaVuelo'], $vuelo['horaSalidaVuelo'])) {
                $_SESSION['mensaje'] = 'No es posible reservar este vuelo porque su fecha y hora de salida ya pasaron.';
                $_SESSION['tipo_mensaje'] = 'warning';
                header('Location: index.php?pagina=vuelos');
                exit;
            }

            // Datos del pasajero titular
            $pasajero = [
                'nombre'   => trim((string)($_POST['nombre'] ?? '')),
                'dni'      => trim((string)($_POST['dni'] ?? '')),
                'email'    => trim((string)($_POST['email'] ?? '')),
                'telefono' => trim((string)($_POST['telefono'] ?? '')),
            ];
            $errorPasajero = primerError(
                errNombrePersona($pasajero['nombre'], 'El nombre del pasajero'),
                errDocumento($pasajero['dni']),
                errEmail($pasajero['email']),
                errTelefono($pasajero['telefono'])
            );
            if ($errorPasajero !== null) {
                $_SESSION['form_reserva'] = $pasajero + ['promocion_id' => $promoId];
                rechazarSiHayError($errorPasajero, 'index.php?pagina=reservar&vuelo=' . $vueloId);
            }
            $pasajero['dni'] = normalizarDocumento($pasajero['dni']);

            $precioFinal = (float)$vuelo['precioVuelo'];
            if ($promoId) {
                // La promoción tiene que ser de la aerolínea del vuelo, estar aprobada y vigente.
                $promo = obtenerPromocionAplicable($promoId, (int)$vuelo['codAerolinea']);
                if (!$promo) {
                    $_SESSION['mensaje'] = 'La promoción seleccionada no está vigente para la aerolínea de este vuelo. Elegí otra o reservá con la tarifa estándar.';
                    $_SESSION['tipo_mensaje'] = 'warning';
                    header('Location: index.php?pagina=reservar&vuelo=' . $vueloId);
                    exit;
                }
                $precioFinal = round($precioFinal * (1 - ((float)$promo['descuentoPromocion'] / 100)), 2);
            }

            $reservaId = crearReserva((int)$user['id'], $vueloId, $promoId, $precioFinal, $pasajero);
            if ($reservaId) {
                $_SESSION['mensaje'] = '¡Reserva #' . $reservaId . ' generada con éxito! Podés abonarla ahora o gestionarla desde Mis Reservas.';
                $_SESSION['tipo_mensaje'] = 'success';
                header('Location: index.php?pagina=reservas');
                exit;
            } else {
                $_SESSION['mensaje'] = 'No fue posible confirmar la reserva. El vuelo se encuentra sin asientos disponibles.';
                $_SESSION['tipo_mensaje'] = 'danger';
                header('Location: index.php?pagina=vuelos');
                exit;
            }

        case 'pagar_reserva':
            if (!usuarioLogueado()) {
                header('Location: index.php?pagina=login');
                exit;
            }
            $user = obtenerUsuario();
            $reservaId = (int)($_POST['reserva_id'] ?? 0);

            $reserva = obtenerReservaPorId($reservaId);
            if (!$reserva || (int)$reserva['codUsuario'] !== (int)$user['id']) {
                $_SESSION['mensaje'] = 'La reserva seleccionada no existe o no te pertenece.';
                $_SESSION['tipo_mensaje'] = 'danger';
                header('Location: index.php?pagina=reservas');
                exit;
            }

            if (!fechaHoraVueloEsFutura($reserva['fechaSalidaVuelo'], $reserva['horaSalidaVuelo'])) {
                $_SESSION['mensaje'] = 'No es posible confirmar el pago porque la fecha y hora de salida del vuelo ya pasaron.';
                $_SESSION['tipo_mensaje'] = 'warning';
                header('Location: index.php?pagina=reservas');
                exit;
            }

            if (confirmarPagoReserva($reservaId, (int)$user['id'])) {
                $reservaDetalle = obtenerReservaPorId($reservaId);
                if ($reservaDetalle) {
                    enviarMailConfirmacionReserva($reservaDetalle);
                }
                $_SESSION['mensaje'] = '¡Pago registrado exitosamente! Comprobante emitido y enviado por correo para la reserva #' . $reservaId . '.';
                $_SESSION['tipo_mensaje'] = 'success';
                header('Location: index.php?pagina=reserva_detalle&id=' . $reservaId);
                exit;
            } else {
                $_SESSION['mensaje'] = 'No se pudo procesar el pago: la reserva ya fue confirmada, cancelada o el vuelo ya partió.';
                $_SESSION['tipo_mensaje'] = 'danger';
                header('Location: index.php?pagina=reservas');
                exit;
            }

        case 'cancelar_reserva':
            if (!usuarioLogueado()) {
                header('Location: index.php?pagina=login');
                exit;
            }
            $user = obtenerUsuario();
            $reservaId = (int)($_POST['reserva_id'] ?? 0);
            $res = cancelarReserva($reservaId, (int)$user['id']);

            $_SESSION['mensaje'] = $res['mensaje'];
            $_SESSION['tipo_mensaje'] = $res['ok'] ? 'warning' : 'danger';
            header('Location: index.php?pagina=reservas');
            exit;

        // --- CONTACTO ---
        case 'contacto':
            $nombreContacto = trim($_POST['nombre'] ?? '');
            $emailContacto = trim($_POST['email'] ?? '');
            $asuntoContacto = trim($_POST['motivo'] ?? '');
            $mensajeContacto = trim($_POST['mensaje'] ?? '');

            rechazarSiHayError(primerError(
                errNombrePersona($nombreContacto),
                errEmail($emailContacto),
                errTexto($asuntoContacto, 'el motivo de la consulta', 1, 100),
                errTexto($mensajeContacto, 'El mensaje', 10, 2000)
            ), 'index.php?pagina=contacto');

            enviarMailContacto($nombreContacto, $emailContacto, $asuntoContacto, $mensajeContacto);

            $_SESSION['mensaje'] = '¡Muchas gracias por comunicarte! Tu mensaje fue registrado y te enviamos una constancia por correo.';
            $_SESSION['tipo_mensaje'] = 'success';
            header('Location: index.php?pagina=contacto');
            exit;
        // --- GESTIÓN CEO ---
        case 'crear_vuelo':
            if (!usuarioLogueado() || !esCeo()) {
                header('Location: index.php?pagina=login');
                exit;
            }

            $usuario = obtenerUsuario();
            $ceoId = (int)$usuario['id'];
            $aerolinea = obtenerAerolineaDeCeo($ceoId);

            if (!$aerolinea) {
                $_SESSION['mensaje'] = 'No tenés una aerolínea asignada.';
                $_SESSION['tipo_mensaje'] = 'danger';
                header('Location: index.php?pagina=ceo_vuelos');
                exit;
            }

            // No confiar en aerolinea_id enviado por el formulario.
            $aeroId = (int)$aerolinea['codAerolinea'];
            $origen = trim($_POST['origen'] ?? '');
            $destino = trim($_POST['destino'] ?? '');
            $fecha = trim($_POST['fecha'] ?? '');
            $hora = trim($_POST['hora'] ?? '');
            $precioOriginal = trim((string)($_POST['precio'] ?? ''));
            $precio = is_numeric($precioOriginal) ? (float)$precioOriginal : 0;
            $asientos = filter_var(
                $_POST['asientos'] ?? null,
                FILTER_VALIDATE_INT
            );
            
            if ($asientos === false) {
                rechazarSiHayError(
                    'La cantidad de asientos debe ser un número entero.',
                    'index.php?pagina=ceo_vuelos'
                );
            }

            rechazarSiHayError(primerError(
                errCiudad($origen, 'El origen'),
                errCiudad($destino, 'El destino'),
                mb_strtolower($origen) === mb_strtolower($destino) ? 'El origen y el destino no pueden ser iguales.' : null,
                errFecha($fecha, 'la fecha de salida'),
                errHora($hora),
                errNumero($precioOriginal, 'El precio', 1000, 10000000),
                errNumero((string)($_POST['asientos'] ?? ''), 'La cantidad de asientos', 1, 500, true)
            ), 'index.php?pagina=ceo_vuelos');

            if (!fechaHoraVueloEsFutura($fecha, $hora)) {
                $_SESSION['mensaje'] = 'La fecha y hora de salida deben ser posteriores al momento actual.';
                $_SESSION['tipo_mensaje'] = 'warning';
            } elseif (crearVuelo($aeroId, $origen, $destino, $fecha, $hora, $precio, $asientos, $ceoId)) {
                $_SESSION['mensaje'] = 'Nuevo vuelo programado con éxito.';
                $_SESSION['tipo_mensaje'] = 'success';
            } else {
                $_SESSION['mensaje'] = 'Ocurrió un error al registrar el vuelo.';
                $_SESSION['tipo_mensaje'] = 'danger';
            }

            header('Location: index.php?pagina=ceo_vuelos');
            exit;

        case 'modificar_vuelo':
            if (!usuarioLogueado() || !esCeo()) {
                header('Location: index.php?pagina=login');
                exit;
            }

            $usuario = obtenerUsuario();
            $ceoId = (int)$usuario['id'];
            $vueloId = (int)($_POST['vuelo_id'] ?? 0);
            $origen = trim($_POST['origen'] ?? '');
            $destino = trim($_POST['destino'] ?? '');
            $fecha = trim($_POST['fecha'] ?? '');
            $hora = trim($_POST['hora'] ?? '');
            $precioOriginal = trim((string)($_POST['precio'] ?? ''));
            $precio = is_numeric($precioOriginal) ? (float)$precioOriginal : 0;
            $asientos = filter_var(
                $_POST['asientos'] ?? null,
                FILTER_VALIDATE_INT
            );

            if ($asientos === false) {
                rechazarSiHayError(
                    'La cantidad de asientos debe ser un número entero.',
                    'index.php?pagina=ceo_vuelos'
                );
            }

            rechazarSiHayError(primerError(
                errCiudad($origen, 'El origen'),
                errCiudad($destino, 'El destino'),
                mb_strtolower($origen) === mb_strtolower($destino)
                    ? 'El origen y el destino no pueden ser iguales.'
                    : null,
                errFecha($fecha, 'la fecha de salida'),
                errHora($hora),
                errNumero($precioOriginal, 'El precio', 1000, 10000000),
                errNumero((string)($_POST['asientos'] ?? ''), 'La cantidad de asientos', 1, 500, true)
            ), 'index.php?pagina=ceo_vuelos');

            if (!fechaHoraVueloEsFutura($fecha, $hora)) {
                $_SESSION['mensaje'] = 'La fecha y hora de salida deben ser posteriores al momento actual.';
                $_SESSION['tipo_mensaje'] = 'warning';
            } elseif (modificarVuelo($vueloId, $origen, $destino, $fecha, $hora, $precio, $asientos, $ceoId)) {
                $_SESSION['mensaje'] = 'Vuelo #' . $vueloId . ' modificado correctamente.';
                $_SESSION['tipo_mensaje'] = 'success';
            } else {
                $_SESSION['mensaje'] = 'No se pudo modificar el vuelo. Verificá que pertenezca a tu aerolínea.';
                $_SESSION['tipo_mensaje'] = 'danger';
            }

            header('Location: index.php?pagina=ceo_vuelos');
            exit;

        case 'eliminar_vuelo':
            if (!usuarioLogueado() || !esCeo()) {
                header('Location: index.php?pagina=login');
                exit;
            }

            $usuario = obtenerUsuario();
            $ceoId = (int)$usuario['id'];
            $vueloId = (int)($_POST['vuelo_id'] ?? 0);

            $res = eliminarVuelo($vueloId, $ceoId);
            $_SESSION['mensaje'] = $res['mensaje'];
            $_SESSION['tipo_mensaje'] = $res['ok'] ? 'success' : 'danger';

            header('Location: index.php?pagina=ceo_vuelos');
            exit;

        case 'crear_promocion_ceo':
            if (!usuarioLogueado() || !esCeo()) {
                header('Location: index.php?pagina=login');
                exit;
            }

            $usuario = obtenerUsuario();
            $ceoId = (int)$usuario['id'];
            $aerolinea = obtenerAerolineaDeCeo($ceoId);

            if (!$aerolinea) {
                $_SESSION['mensaje'] = 'No tenés una aerolínea asignada.';
                $_SESSION['tipo_mensaje'] = 'danger';
                header('Location: index.php?pagina=ceo_promociones');
                exit;
            }

            $aeroId = (int)$aerolinea['codAerolinea'];
            $desc = trim($_POST['descripcion'] ?? '');
            $descuento = (float)($_POST['descuento'] ?? 0);
            $inicio = trim($_POST['fecha_inicio'] ?? '') ?: null;
            $fin = trim($_POST['fecha_fin'] ?? '') ?: null;

            rechazarSiHayError(primerError(
                errTexto($desc, 'La descripción', 5, 200),
                errNumero((string)($_POST['descuento'] ?? ''), 'El porcentaje de descuento', 1, 90, true),
                errFecha((string)$inicio, 'la fecha de inicio', false),
                errFecha((string)$fin, 'la fecha de fin', false)
            ), 'index.php?pagina=ceo_promociones');

            if (($errorFechas = validarRangoFechas($inicio, $fin)) !== null) {
                $_SESSION['mensaje'] = $errorFechas;
                $_SESSION['tipo_mensaje'] = 'warning';
                header('Location: index.php?pagina=ceo_promociones');
                exit;
            }

            if (crearPromocion($aeroId, $desc, $descuento, $inicio, $fin, $ceoId)) {
                $_SESSION['mensaje'] = 'Promoción remitida para revisión.';
                $_SESSION['tipo_mensaje'] = 'info';
            } else {
                $_SESSION['mensaje'] = 'Error al crear la solicitud de promoción.';
                $_SESSION['tipo_mensaje'] = 'danger';
            }

            header('Location: index.php?pagina=ceo_promociones');
            exit;

        case 'eliminar_promocion_ceo':
            if (!usuarioLogueado() || !esCeo()) {
                header('Location: index.php?pagina=login');
                exit;
            }

            $usuario = obtenerUsuario();
            $ceoId = (int)$usuario['id'];
            $promoId = (int)($_POST['promocion_id'] ?? 0);

            if (eliminarPromocion($promoId, $ceoId)) {
                $_SESSION['mensaje'] = 'Promoción retirada correctamente.';
                $_SESSION['tipo_mensaje'] = 'success';
            } else {
                $_SESSION['mensaje'] = 'No se pudo eliminar la promoción. Verificá que pertenezca a tu aerolínea.';
                $_SESSION['tipo_mensaje'] = 'danger';
            }

            header('Location: index.php?pagina=ceo_promociones');
            exit;

        // --- GESTIÓN ADMINISTRADOR ---
        case 'crear_aerolinea':
            if (!usuarioLogueado() || !esAdmin()) {
                header('Location: index.php?pagina=login');
                exit;
            }
            $nombre = trim($_POST['nombre'] ?? '');
            $iata = trim($_POST['codigo_iata'] ?? '');
            $pais = trim($_POST['cod_pais'] ?? 'ARG');
            $ceoId = !empty($_POST['ceo_id']) ? (int)$_POST['ceo_id'] : null;
            $desc = trim($_POST['descripcion'] ?? '');

            rechazarSiHayError(primerError(
                errTexto($nombre, 'El nombre de la aerolínea', 2, 100),
                preg_match('/^[A-Za-z0-9]{2,3}$/', $iata) ? null : 'El código IATA debe tener 2 o 3 letras o números (por ejemplo, AR).',
                errCodigoLetras($pais, 'El código de país', 3, 3),
                errTexto($desc, 'La descripción', 0, 200)
            ), 'index.php?pagina=admin_aerolineas');

            if (crearAerolinea($nombre, $iata, $pais, $ceoId, $desc)) {
                $_SESSION['mensaje'] = 'Aerolínea "' . htmlspecialchars($nombre) . '" dada de alta con éxito.';
                $_SESSION['tipo_mensaje'] = 'success';
            } else {
                $_SESSION['mensaje'] = 'Error al dar de alta la aerolínea.';
                $_SESSION['tipo_mensaje'] = 'danger';
            }
            header('Location: index.php?pagina=admin_aerolineas');
            exit;

        case 'modificar_aerolinea':
            if (!usuarioLogueado() || !esAdmin()) {
                header('Location: index.php?pagina=login');
                exit;
            }
            $aeroId = (int)($_POST['aerolinea_id'] ?? 0);
            $nombre = trim($_POST['nombre'] ?? '');
            $iata = trim($_POST['codigo_iata'] ?? '');
            $pais = trim($_POST['cod_pais'] ?? 'ARG');
            $ceoId = !empty($_POST['ceo_id']) ? (int)$_POST['ceo_id'] : null;
            $desc = trim($_POST['descripcion'] ?? '');

            rechazarSiHayError(primerError(
                errTexto($nombre, 'El nombre de la aerolínea', 2, 100),
                preg_match('/^[A-Za-z0-9]{2,3}$/', $iata) ? null : 'El código IATA debe tener 2 o 3 letras o números (por ejemplo, AR).',
                errCodigoLetras($pais, 'El código de país', 3, 3),
                errTexto($desc, 'La descripción', 0, 200)
            ), 'index.php?pagina=admin_aerolineas');

            if (modificarAerolinea($aeroId, $nombre, $iata, $pais, $ceoId, $desc)) {
                $_SESSION['mensaje'] = 'Aerolínea actualizada correctamente.';
                $_SESSION['tipo_mensaje'] = 'success';
            } else {
                $_SESSION['mensaje'] = 'Error al modificar la aerolínea.';
                $_SESSION['tipo_mensaje'] = 'danger';
            }
            header('Location: index.php?pagina=admin_aerolineas');
            exit;

        case 'eliminar_aerolinea':
            if (!usuarioLogueado() || !esAdmin()) {
                header('Location: index.php?pagina=login');
                exit;
            }
            $aeroId = (int)($_POST['aerolinea_id'] ?? 0);
            $res = eliminarAerolinea($aeroId);
            $_SESSION['mensaje'] = $res['mensaje'];
            $_SESSION['tipo_mensaje'] = $res['ok'] ? 'success' : 'danger';
            header('Location: index.php?pagina=admin_aerolineas');
            exit;

        case 'aprobar_promocion':
            if (!usuarioLogueado() || !esAdmin()) {
                header('Location: index.php?pagina=login');
                exit;
            }
            $promoId = (int)($_POST['promocion_id'] ?? 0);
            $estado = ($_POST['estado'] ?? '') === 'aprobada' ? 'aprobada' : 'denegada';

            // Regla de negocio: sólo una promoción vigente por aerolínea en un momento dado.
            if ($estado === 'aprobada' && ($otra = buscarPromocionAprobadaSuperpuesta($promoId))) {
                $hasta = $otra['fechaFin'] ? ' (vigente hasta el ' . date('d/m/Y', strtotime($otra['fechaFin'])) . ')' : '';
                $_SESSION['mensaje'] = 'No se puede aprobar la promoción #' . $promoId . ': la aerolínea ya tiene aprobada la promoción #'
                    . $otra['codPromocion'] . ' "' . $otra['descripcionPromocion'] . '"' . $hasta
                    . ' y sus fechas se superponen. Sólo puede haber una promoción vigente por aerolínea.';
                $_SESSION['tipo_mensaje'] = 'danger';
                header('Location: index.php?pagina=admin_promociones');
                exit;
            }

            cambiarEstadoPromocion($promoId, $estado);
            $_SESSION['mensaje'] = 'Promoción #' . $promoId . ' marcada como: ' . strtoupper($estado) . '.';
            $_SESSION['tipo_mensaje'] = $estado === 'aprobada' ? 'success' : 'warning';
            header('Location: index.php?pagina=admin_promociones');
            exit;

        case 'crear_novedad':
            if (!usuarioLogueado() || !esAdmin()) {
                header('Location: index.php?pagina=login');
                exit;
            }
            $user = obtenerUsuario();
            $texto = trim($_POST['texto'] ?? '');
            $fPub = trim($_POST['fecha_publicacion'] ?? date('Y-m-d'));
            $fExp = trim($_POST['fecha_expiracion'] ?? date('Y-m-d', strtotime('+30 days')));

            rechazarSiHayError(primerError(
                errTexto($texto, 'El texto de la novedad', 10, 200),
                errFecha($fPub, 'la fecha de publicación'),
                errFecha($fExp, 'la fecha de expiración')
            ), 'index.php?pagina=admin_novedades');

            if (($errorFechas = validarRangoFechas($fPub, $fExp)) !== null) {
                $_SESSION['mensaje'] = $errorFechas;
                $_SESSION['tipo_mensaje'] = 'warning';
                header('Location: index.php?pagina=admin_novedades');
                exit;
            }

            if (crearNovedad((int)$user['id'], $texto, $fPub, $fExp)) {
                $_SESSION['mensaje'] = 'Comunicado oficial publicado con éxito.';
                $_SESSION['tipo_mensaje'] = 'success';
            } else {
                $_SESSION['mensaje'] = 'Error al publicar comunicado.';
                $_SESSION['tipo_mensaje'] = 'danger';
            }
            header('Location: index.php?pagina=admin_novedades');
            exit;

        case 'modificar_novedad':
            if (!usuarioLogueado() || !esAdmin()) {
                header('Location: index.php?pagina=login');
                exit;
            }
            $novId = (int)($_POST['novedad_id'] ?? 0);
            $texto = trim($_POST['texto'] ?? '');
            $fPub = trim($_POST['fecha_publicacion'] ?? date('Y-m-d'));
            $fExp = trim($_POST['fecha_expiracion'] ?? date('Y-m-d', strtotime('+30 days')));

            rechazarSiHayError(primerError(
                errTexto($texto, 'El texto de la novedad', 10, 200),
                errFecha($fPub, 'la fecha de publicación'),
                errFecha($fExp, 'la fecha de expiración')
            ), 'index.php?pagina=admin_novedades&editar=' . $novId);

            if (($errorFechas = validarRangoFechas($fPub, $fExp)) !== null) {
                $_SESSION['mensaje'] = $errorFechas;
                $_SESSION['tipo_mensaje'] = 'warning';
                header('Location: index.php?pagina=admin_novedades&editar=' . $novId);
                exit;
            }

            if (modificarNovedad($novId, $texto, $fPub, $fExp)) {
                $_SESSION['mensaje'] = 'Comunicado #' . $novId . ' modificado.';
                $_SESSION['tipo_mensaje'] = 'success';
            } else {
                $_SESSION['mensaje'] = 'Error al actualizar el comunicado.';
                $_SESSION['tipo_mensaje'] = 'danger';
            }
            header('Location: index.php?pagina=admin_novedades');
            exit;

        case 'eliminar_novedad':
            if (!usuarioLogueado() || !esAdmin()) {
                header('Location: index.php?pagina=login');
                exit;
            }
            $novId = (int)($_POST['novedad_id'] ?? 0);
            eliminarNovedad($novId);
            $_SESSION['mensaje'] = 'Comunicado eliminado.';
            $_SESSION['tipo_mensaje'] = 'secondary';
            header('Location: index.php?pagina=admin_novedades');
            exit;

        case 'cambiar_estado_usuario':
            if (!usuarioLogueado() || !esAdmin()) {
                header('Location: index.php?pagina=login');
                exit;
            }
            $usrId = (int)($_POST['usuario_id'] ?? 0);
            $nuevoEstado = $_POST['nuevo_estado'] ?? 'activo';
            $tipoUsuario = !empty($_POST['tipo_usuario']) ? (string)$_POST['tipo_usuario'] : null;

            if (cambiarEstadoUsuario($usrId, $nuevoEstado, $tipoUsuario)) {
                $_SESSION['mensaje'] = 'Estado del usuario #' . $usrId . ' modificado a ' . $nuevoEstado . '.';
                $_SESSION['tipo_mensaje'] = 'success';
            } else {
                $_SESSION['mensaje'] = 'Error al modificar estado del usuario.';
                $_SESSION['tipo_mensaje'] = 'danger';
            }
            header('Location: index.php?pagina=admin_usuarios');
            exit;
    }
}

// ==========================================
// ENRUTADOR DE VISTAS (GET)
// ==========================================

$pagina = $_GET['pagina'] ?? 'inicio';

// Enlace de validación del registro recibido por correo
if ($pagina === 'validar_cuenta') {
    $resultado = validarEmailConToken((string)($_GET['token'] ?? ''));
    if ($resultado['ok']) {
        $_SESSION['mensaje'] = '¡Listo! Tu correo ' . $resultado['email'] . ' quedó validado. Ya podés iniciar sesión.';
        $_SESSION['tipo_mensaje'] = 'success';
    } elseif ($resultado['motivo'] === 'expirado') {
        $_SESSION['mensaje'] = 'El enlace de validación venció. Pedí uno nuevo desde el formulario de abajo.';
        $_SESSION['tipo_mensaje'] = 'warning';
        $_SESSION['email_sin_validar'] = $resultado['email'];
    } else {
        $_SESSION['mensaje'] = 'El enlace de validación no es válido o ya fue utilizado. Si ya validaste tu cuenta, iniciá sesión normalmente.';
        $_SESSION['tipo_mensaje'] = 'danger';
    }
    header('Location: index.php?pagina=login');
    exit;
}
// Enlace de recuperación de contraseña recibido por correo
if ($pagina === 'restablecer_clave') {
    $tokenRecuperacion = (string)($_GET['token'] ?? '');

    if (!tokenRecuperacionEsValido($tokenRecuperacion)) {
        $_SESSION['mensaje'] = 'El enlace de recuperación es inválido o venció. Solicitá uno nuevo.';
        $_SESSION['tipo_mensaje'] = 'warning';
        header('Location: index.php?pagina=recuperar_clave');
        exit;
    }
}


// Rutas exclusivas de Pasajeros / Usuarios Autenticados
$rutasPasajeros = ['perfil', 'reservas', 'reserva_detalle', 'historial'];
if (in_array($pagina, $rutasPasajeros, true) && !usuarioLogueado()) {
    header('Location: index.php?pagina=login&volver=' . urlencode($pagina));
    exit;
}

// Rutas exclusivas de Administrador
if (str_starts_with($pagina, 'admin_')) {
    if (!usuarioLogueado() || !esAdmin()) {
        header('Location: index.php?pagina=login');
        exit;
    }
}

// Rutas exclusivas de CEO de Aerolínea
if (str_starts_with($pagina, 'ceo_')) {
    if (!usuarioLogueado() || !esCeo()) {
        header('Location: index.php?pagina=login');
        exit;
    }
}

// Redirección amigable de página "panel" según rol
if ($pagina === 'panel') {
    if (!usuarioLogueado()) {
        header('Location: index.php?pagina=login');
        exit;
    }
    if (esAdmin()) {
        header('Location: index.php?pagina=admin_panel');
        exit;
    }
    if (esCeo()) {
        header('Location: index.php?pagina=ceo_panel');
        exit;
    }
    header('Location: index.php?pagina=reservas');
    exit;
}

// Mapa exhaustivo de vistas del sistema
$vistasDisponibles = [
    // Públicas y Pasajeros
    'inicio'             => __DIR__ . '/../app/views/inicio.php',
    'vuelos'             => __DIR__ . '/../app/views/vuelos.php',
    'vuelo_detalle'      => __DIR__ . '/../app/views/vuelo_detalle.php',
    'reservar'           => __DIR__ . '/../app/views/reservar.php',
    'reservas'           => __DIR__ . '/../app/views/reservas.php',
    'reserva_detalle'    => __DIR__ . '/../app/views/reserva_detalle.php',
    'historial'          => __DIR__ . '/../app/views/historial.php',
    'aerolineas'         => __DIR__ . '/../app/views/aerolineas.php',
    'aerolinea_detalle'  => __DIR__ . '/../app/views/aerolinea_detalle.php',
    'promociones'        => __DIR__ . '/../app/views/promociones.php',
    'novedades'          => __DIR__ . '/../app/views/novedades.php',
    'mapa_sitio'         => __DIR__ . '/../app/views/mapa_sitio.php',
    'mapa'               => __DIR__ . '/../app/views/mapa_sitio.php',
    '404'                => __DIR__ . '/../app/views/404.php',
    'contacto'           => __DIR__ . '/../app/views/contacto.php',
    'terminos'           => __DIR__ . '/../app/views/terminos.php',
    // Autenticación y Perfil
    'login'              => __DIR__ . '/../app/views/login.php',
    'registro'           => __DIR__ . '/../app/views/registro.php',
    'recuperar_clave'    => __DIR__ . '/../app/views/recuperar_clave.php',
    'restablecer_clave'  => __DIR__ . '/../app/views/restablecer_clave.php',
    'perfil'             => __DIR__ . '/../app/views/perfil.php',
    // Panel y Gestión CEO
    'ceo_panel'          => __DIR__ . '/../app/views/ceo/panel.php',
    'ceo_vuelos'         => __DIR__ . '/../app/views/ceo/vuelos.php',
    'ceo_promociones'    => __DIR__ . '/../app/views/ceo/promociones.php',
    'ceo_reportes'       => __DIR__ . '/../app/views/ceo/reportes.php',
    // Panel y Gestión Administrador
    'admin_panel'        => __DIR__ . '/../app/views/admin/panel.php',
    'admin_aerolineas'   => __DIR__ . '/../app/views/admin/aerolineas.php',
    'admin_promociones'  => __DIR__ . '/../app/views/admin/promociones.php',
    'admin_novedades'    => __DIR__ . '/../app/views/admin/novedades.php',
    'admin_usuarios'     => __DIR__ . '/../app/views/admin/usuarios.php',
    'admin_reportes'     => __DIR__ . '/../app/views/admin/reportes.php',
];

if (!array_key_exists($pagina, $vistasDisponibles)) {
    http_response_code(404);
    $vistaArchivo = $vistasDisponibles['404'];
} else {
    $vistaArchivo = $vistasDisponibles[$pagina];
}

// RENDERIZADO DEL LAYOUT
require __DIR__ . '/../app/views/layouts/header.php';
require $vistaArchivo;
require __DIR__ . '/../app/views/layouts/footer.php';
