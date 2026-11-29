
<?php
?>

<div class="row justify-content-center py-4">
    <div class="col-md-7 col-lg-5">
        <div class="card shadow-sm border-0 rounded-4 p-4 p-md-5 bg-white">
            <div class="text-center mb-4">
                <div class="rounded-circle bg-warning bg-opacity-10 text-warning mx-auto mb-3 d-flex align-items-center justify-content-center" style="width: 60px; height: 60px;">
                    <i class="bi bi-shield-lock-fill fs-2 text-warning"></i>
                </div>
                <h1 class="h4 fw-bold mb-1">Crear nueva contraseña</h1>
                <p class="text-muted small">
                    Ingresá tu nueva contraseña y confirmala para recuperar el acceso a tu cuenta.
                </p>
            </div>

            <form method="post" action="index.php" class="needs-validation" novalidate data-validar>
                <input type="hidden" name="accion" value="restablecer_clave">
                <?= campoCsrf() ?>
                <input type="hidden" name="token" value="<?= htmlspecialchars($tokenRecuperacion ?? '', ENT_QUOTES, 'UTF-8') ?>">

                <div class="mb-3">
                    <label for="nueva-clave" class="form-label small fw-bold">Nueva contraseña</label>
                    <input type="password" class="form-control" id="nueva-clave"
                           name="clave" required minlength="6" maxlength="72"
                           placeholder="Mínimo 6 caracteres">
                </div>

                <div class="mb-4">
                    <label for="confirmar-clave" class="form-label small fw-bold">Confirmar contraseña</label>
                    <input type="password" class="form-control" id="confirmar-clave"
                           name="confirmar" required minlength="6" maxlength="72"
                           placeholder="Repetí tu contraseña">
                </div>

                <button type="submit" class="btn btn-despegar w-100 py-2 shadow-sm mb-3">
                    <i class="bi bi-check-circle-fill me-1"></i>Guardar nueva contraseña
                </button>

                <div class="text-center small">
                    <a href="index.php?pagina=login" class="text-decoration-none">
                        Volver al inicio de sesión
                    </a>
                </div>
            </form>
        </div>
    </div>
</div>
