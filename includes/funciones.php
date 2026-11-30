<?php
require_once __DIR__ . '/../config/base_datos.php';

function escapar(?string $valor): string
{
    return htmlspecialchars($valor ?? '', ENT_QUOTES, 'UTF-8');
}

/** Escapa el texto, convierte URLs http(s) en enlaces y respeta saltos de línea. */
function texto_con_enlaces(?string $texto): string
{
    $seguro = escapar($texto);
    if ($seguro === '') {
        return '';
    }

    $conEnlaces = preg_replace_callback(
        '#https?://[^\s<]+#i',
        static function (array $coincidencias): string {
            $url = $coincidencias[0];
            $sufijo = '';
            if (preg_match('/[.,;:!?)\]]+$/', $url, $final)) {
                $sufijo = $final[0];
                $url = substr($url, 0, -strlen($sufijo));
            }
            if ($url === '') {
                return $coincidencias[0];
            }
            return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $url . '</a>' . $sufijo;
        },
        $seguro
    );

    return nl2br($conEnlaces ?? $seguro);
}

function ruta_app_base(): string
{
    $ruta = parse_url(URL_APP, PHP_URL_PATH) ?: '';
    return rtrim(str_replace('\\', '/', $ruta), '/');
}

function ruta_relativa_actual(): string
{
    $uri = $_SERVER['REQUEST_URI'] ?? '/panel.php';
    $partes = parse_url($uri);
    $path = $partes['path'] ?? '/panel.php';
    $base = ruta_app_base();
    if ($base !== '' && strpos($path, $base) === 0) {
        $path = substr($path, strlen($base));
    }
    $path = ltrim($path, '/');
    if ($path === '') {
        $path = 'panel.php';
    }
    if (!empty($partes['query'])) {
        $path .= '?' . $partes['query'];
    }
    return $path;
}

function url_interna_segura(string $ruta): string
{
    $ruta = trim($ruta);
    if ($ruta === '') {
        return URL_APP . '/panel.php';
    }

    if (preg_match('#^https?://#i', $ruta)) {
        $destino = parse_url($ruta);
        $base = parse_url(URL_APP);
        $mismoHost = isset($destino['host'], $base['host'])
            && strcasecmp($destino['host'], $base['host']) === 0;
        if (!$mismoHost) {
            return URL_APP . '/panel.php';
        }
        $ruta = ($destino['path'] ?? '/') . (isset($destino['query']) ? '?' . $destino['query'] : '');
    }

    $path = parse_url($ruta, PHP_URL_PATH) ?? $ruta;
    $query = parse_url($ruta, PHP_URL_QUERY);
    $base = ruta_app_base();
    if ($base !== '' && (strpos($path, $base . '/') === 0 || $path === $base)) {
        $path = substr($path, strlen($base));
    }
    $path = ltrim($path, '/');
    if ($path === '') {
        $path = 'panel.php';
    }

    return URL_APP . '/' . $path . ($query ? '?' . $query : '');
}

function redirigir(string $ruta): void
{
    header('Location: ' . url_interna_segura($ruta));
    exit;
}

function mensaje_flash(string $tipo, string $mensaje): void
{
    $_SESSION['mensaje'] = ['tipo' => $tipo, 'mensaje' => $mensaje];
}

function obtener_mensaje(): ?array
{
    $mensaje = $_SESSION['mensaje'] ?? null;
    unset($_SESSION['mensaje']);
    if (!is_array($mensaje) || !isset($mensaje['tipo'], $mensaje['mensaje'])) {
        return null;
    }
    return $mensaje;
}

function usuario_sesion_valida($usuario): bool
{
    return is_array($usuario)
        && isset($usuario['id'], $usuario['name'], $usuario['role'])
        && is_string($usuario['name'])
        && is_string($usuario['role'])
        && $usuario['role'] !== '';
}

function esta_logueado(): bool
{
    return usuario_sesion_valida($_SESSION['usuario'] ?? null);
}

function usuario_actual(): ?array
{
    $usuario = usuario_real();
    if ($usuario && !empty($_SESSION['vista_estudiante']) && puede_cambiar_vista($usuario)) {
        $copia = $usuario;
        $copia['role'] = 'student';
        $copia['_rol_real'] = $usuario['role'];
        return $copia;
    }
    return $usuario;
}

function usuario_real(): ?array
{
    $usuario = $_SESSION['usuario'] ?? null;
    return usuario_sesion_valida($usuario) ? $usuario : null;
}

function esta_en_vista_estudiante(): bool
{
    $usuario = usuario_real();
    return $usuario && !empty($_SESSION['vista_estudiante']) && puede_cambiar_vista($usuario);
}

function activar_vista_estudiante(): void
{
    $_SESSION['vista_estudiante'] = true;
}

function desactivar_vista_estudiante(): void
{
    unset($_SESSION['vista_estudiante']);
}

function requiere_sesion(): void
{
    if (!esta_logueado()) {
        mensaje_flash('warning', 'Debes iniciar sesión para continuar.');
        redirigir('iniciar-sesion.php');
    }
    $pagina = basename($_SERVER['PHP_SELF'] ?? '');
    if (usuario_debe_cambiar_clave() && $pagina !== 'cambiar-contrasena.php') {
        redirigir('cambiar-contrasena.php');
    }
    registrar_presencia();
}

function puede_editar_usuarios(?array $usuario = null): bool
{
    return es_admin($usuario ?? usuario_real());
}

function usuario_debe_cambiar_clave(?array $usuario = null): bool
{
    $usuario = $usuario ?? usuario_real();
    if (!$usuario) {
        return false;
    }
    if (array_key_exists('must_change_password', $usuario)) {
        return !empty($usuario['must_change_password']);
    }
    try {
        $consulta = bd()->prepare('SELECT must_change_password FROM users WHERE id = ? LIMIT 1');
        $consulta->execute([(int) $usuario['id']]);
        return (bool) $consulta->fetchColumn();
    } catch (PDOException $e) {
        return false;
    }
}

function generar_contrasena_temporal(int $longitud = 8): string
{
    $caracteres = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $max = strlen($caracteres) - 1;
    $clave = '';
    for ($i = 0; $i < $longitud; $i++) {
        $clave .= $caracteres[random_int(0, $max)];
    }
    return $clave;
}

function asignar_contrasena_temporal(int $idUsuario): ?string
{
    if ($idUsuario < 1) {
        return null;
    }
    $clave = generar_contrasena_temporal();
    try {
        $consulta = bd()->prepare('UPDATE users SET password = ?, must_change_password = 1 WHERE id = ?');
        $consulta->execute([password_hash($clave, PASSWORD_DEFAULT), $idUsuario]);
        return $clave;
    } catch (PDOException $e) {
        error_log('No se pudo asignar contraseña temporal: ' . $e->getMessage());
        return null;
    }
}

function requiere_rol($roles): void
{
    requiere_sesion();
    $roles = (array) $roles;
    $usuario = usuario_actual();
    $real = usuario_real();
    if (!in_array($usuario['role'], $roles, true) && !in_array($real['role'], $roles, true)) {
        mensaje_flash('danger', 'No tienes permiso para acceder a esta sección.');
        redirigir('panel.php');
    }
}

function etiqueta_rol(string $rol): string
{
    switch ($rol) {
        case 'admin': return 'Administrador';
        case 'gestor': return 'Gestor';
        case 'teacher': return 'Docente';
        case 'student': return 'Estudiante';
        default: return $rol;
    }
}

function insignia_rol(string $rol): string
{
    switch ($rol) {
        case 'admin': $clase = 'bg-danger'; break;
        case 'gestor': $clase = 'bg-warning text-dark'; break;
        case 'teacher': $clase = 'bg-primary'; break;
        case 'student': $clase = 'bg-success'; break;
        default: $clase = 'bg-secondary';
    }
    return '<span class="badge ' . $clase . '">' . escapar(etiqueta_rol($rol)) . '</span>';
}

function roles_sistema(): array
{
    return ['admin', 'gestor', 'teacher', 'student'];
}

function es_admin(?array $usuario = null): bool
{
    $usuario = $usuario ?? usuario_actual();
    return ($usuario['role'] ?? '') === 'admin';
}

function es_admin_o_gestor(?array $usuario = null): bool
{
    $usuario = $usuario ?? usuario_actual();
    return in_array($usuario['role'] ?? '', ['admin', 'gestor'], true);
}

function puede_cambiar_vista(?array $usuario = null): bool
{
    $usuario = $usuario ?? usuario_real();
    return in_array($usuario['role'] ?? '', ['admin', 'gestor', 'teacher'], true);
}

function puede_eliminar(?array $usuario = null): bool
{
    return es_admin($usuario);
}

function puede_eliminar_curso(array $curso, ?array $usuario = null): bool
{
    $usuario = $usuario ?? usuario_actual();
    if (!$usuario) {
        return false;
    }
    if (es_admin($usuario)) {
        return true;
    }
    return ($usuario['role'] ?? '') === 'teacher' && (int) $curso['teacher_id'] === (int) $usuario['id'];
}

function insignia_estado(string $estado): string
{
    $mapa = [
        'draft' => ['bg-secondary', 'Borrador'],
        'published' => ['bg-success', 'Publicado'],
        'archived' => ['bg-dark', 'Archivado'],
        'active' => ['bg-success', 'Activo'],
        'completed' => ['bg-info', 'Completado'],
        'dropped' => ['bg-warning text-dark', 'Retirado'],
    ];
    [$clase, $etiqueta] = $mapa[$estado] ?? ['bg-secondary', $estado];
    return '<span class="badge ' . $clase . '">' . escapar($etiqueta) . '</span>';
}

function formatear_fecha(?string $fechaHora, bool $conHora = false): string
{
    if (!$fechaHora) {
        return '—';
    }
    $marca = strtotime($fechaHora);
    return $conHora ? date('d/m/Y H:i', $marca) : date('d/m/Y', $marca);
}

function datos_leccion_lista(array $leccion): array
{
    $titulo = trim((string) ($leccion['title'] ?? ''));
    $fechaRaw = $leccion['lesson_date'] ?? null;
    $fecha = $fechaRaw ? formatear_fecha($fechaRaw) : '';
    if ($fecha !== '' && $fecha !== '—') {
        $sufijo = ' ' . $fecha;
        if (strlen($titulo) >= strlen($sufijo) && substr($titulo, -strlen($sufijo)) === $sufijo) {
            $titulo = trim(substr($titulo, 0, -strlen($sufijo)));
        }
    }
    return ['titulo' => $titulo, 'fecha' => $fecha];
}

function token_csrf(): string
{
    if (empty($_SESSION['token_csrf'])) {
        $_SESSION['token_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['token_csrf'];
}

function liberar_sesion(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

function reabrir_sesion(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
}

function campo_csrf(): string
{
    return '<input type="hidden" name="token_csrf" value="' . escapar(token_csrf()) . '">';
}

function verificar_csrf(): void
{
    $token = $_POST['token_csrf'] ?? '';
    if (!is_string($token) || !hash_equals(token_csrf(), $token)) {
        mensaje_flash('danger', 'Token de seguridad inválido. Intenta de nuevo.');
        redirigir($_SERVER['HTTP_REFERER'] ?? 'panel.php');
    }
}

function esta_matriculado(int $idCurso, ?int $idEstudiante = null): bool
{
    $idEstudiante = $idEstudiante ?? (usuario_actual()['id'] ?? 0);
    $consulta = bd()->prepare('SELECT id FROM enrollments WHERE course_id = ? AND student_id = ? AND status = "active"');
    $consulta->execute([$idCurso, $idEstudiante]);
    return (bool) $consulta->fetch();
}

function puede_acceder_curso(array $curso): bool
{
    return acceso_curso($curso)['permitido'];
}

function acceso_curso(array $curso, ?array $usuario = null): array
{
    $usuario = $usuario ?? usuario_actual();
    $denegado = [
        'permitido' => false,
        'es_propietario' => false,
        'docente_modulo' => false,
        'docente_colega' => false,
        'mostrar_progreso' => false,
    ];
    if (!$usuario) {
        return $denegado;
    }

    $idCurso = (int) $curso['id'];
    $esPropietario = es_propietario_curso($curso, $usuario);
    $docenteModulo = !$esPropietario
        && ($usuario['role'] ?? '') === 'teacher'
        && es_docente_modulo_curso($idCurso, (int) $usuario['id']);
    // Si imparte al menos un curso/módulo, puede consultar el resto (sin poderes de edición).
    $docenteColega = !$esPropietario && !$docenteModulo
        && ($usuario['role'] ?? '') === 'teacher'
        && docente_imparte_algun_curso((int) $usuario['id']);
    $matriculado = false;
    if (($usuario['role'] ?? '') === 'student' || (!$esPropietario && !$docenteModulo && !$docenteColega)) {
        $matriculado = esta_matriculado($idCurso, (int) $usuario['id']);
    }

    return [
        'permitido' => $esPropietario || $docenteModulo || $docenteColega || $matriculado,
        'es_propietario' => $esPropietario,
        'docente_modulo' => $docenteModulo,
        'docente_colega' => $docenteColega,
        'mostrar_progreso' => ($usuario['role'] ?? '') === 'student' && $matriculado,
    ];
}

function obtener_curso(int $id): ?array
{
    $consulta = bd()->prepare(
        'SELECT c.*, cat.name AS category_name, u.name AS teacher_name
         FROM courses c
         LEFT JOIN categories cat ON cat.id = c.category_id
         JOIN users u ON u.id = c.teacher_id
         WHERE c.id = ?'
    );
    $consulta->execute([$id]);
    $curso = $consulta->fetch();
    return $curso ?: null;
}

function obtener_leccion(int $id, bool $incluirContenido = true): ?array
{
    $columnas = 'l.id, l.course_id, l.subcourse_id, l.title, l.lesson_date, l.video_url, l.attachment, l.sort_order, l.is_published';
    if ($incluirContenido) {
        $columnas .= ', l.content';
    }
    $consulta = bd()->prepare(
        "SELECT $columnas, c.title AS course_title, c.teacher_id,
                s.title AS subcourse_title, s.sort_order AS subcourse_sort
         FROM lessons l
         JOIN courses c ON c.id = l.course_id
         LEFT JOIN subcourses s ON s.id = l.subcourse_id
         WHERE l.id = ?"
    );
    $consulta->execute([$id]);
    $leccion = $consulta->fetch();
    return $leccion ?: null;
}

function obtener_subcursos_curso(int $idCurso): array
{
    $consulta = bd()->prepare(
        'SELECT s.*, u.name AS teacher_name
         FROM subcourses s
         LEFT JOIN users u ON u.id = s.teacher_id
         WHERE s.course_id = ?
         ORDER BY s.sort_order, s.id'
    );
    $consulta->execute([$idCurso]);
    return $consulta->fetchAll();
}

function contar_subcursos_curso(int $idCurso): int
{
    return contar_consulta('SELECT COUNT(*) FROM subcourses WHERE course_id = ?', [$idCurso]);
}

function asegurar_subcurso_default(int $idCurso): int
{
    $consulta = bd()->prepare('SELECT id FROM subcourses WHERE course_id = ? ORDER BY sort_order, id LIMIT 1');
    $consulta->execute([$idCurso]);
    $id = $consulta->fetchColumn();
    if ($id) {
        return (int) $id;
    }
    $insert = bd()->prepare('INSERT INTO subcourses (course_id, title, sort_order) VALUES (?, ?, 1)');
    $insert->execute([$idCurso, 'Contenido']);
    return (int) bd()->lastInsertId();
}

function obtener_subcurso(int $id, ?int $idCurso = null): ?array
{
    $sql = 'SELECT s.*, u.name AS teacher_name
            FROM subcourses s
            LEFT JOIN users u ON u.id = s.teacher_id
            WHERE s.id = ?';
    $params = [$id];
    if ($idCurso !== null) {
        $sql .= ' AND s.course_id = ?';
        $params[] = $idCurso;
    }
    $consulta = bd()->prepare($sql);
    $consulta->execute($params);
    $subcurso = $consulta->fetch();
    return $subcurso ?: null;
}

function id_docente_asignable(int $idDocente): ?int
{
    if ($idDocente <= 0) {
        return null;
    }
    $consulta = bd()->prepare('SELECT id FROM users WHERE id = ? AND status = 1 AND role IN ("teacher", "admin")');
    $consulta->execute([$idDocente]);
    $id = $consulta->fetchColumn();
    return $id ? (int) $id : null;
}

function obtener_docentes_activos(): array
{
    return bd()->query(
        'SELECT id, name FROM users WHERE status = 1 AND role IN ("teacher", "admin") ORDER BY name'
    )->fetchAll();
}

function obtener_lecciones_curso(int $idCurso): array
{
    $consulta = bd()->prepare(
        'SELECT l.id, l.course_id, l.subcourse_id, l.title, l.lesson_date, l.video_url,
                l.attachment, l.sort_order, l.is_published,
                s.title AS subcourse_title, s.sort_order AS subcourse_sort
         FROM lessons l
         LEFT JOIN subcourses s ON s.id = l.subcourse_id
         WHERE l.course_id = ?
         ORDER BY COALESCE(s.sort_order, 999), s.id, l.sort_order, l.id'
    );
    $consulta->execute([$idCurso]);
    return $consulta->fetchAll();
}

function obtener_siguiente_orden_leccion(int $idSubcurso): int
{
    $consulta = bd()->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM lessons WHERE subcourse_id = ?');
    $consulta->execute([$idSubcurso]);
    return (int) $consulta->fetchColumn() + 1;
}

function reordenar_lecciones_curso(array $idsOrdenados, int $idCurso, int $idSubcurso): bool
{
    $idsOrdenados = array_values(array_filter(array_map('intval', $idsOrdenados)));
    if (!$idsOrdenados) {
        return true;
    }

    $placeholders = implode(',', array_fill(0, count($idsOrdenados), '?'));
    $consulta = bd()->prepare(
        "SELECT id FROM lessons WHERE course_id = ? AND subcourse_id = ? AND id IN ($placeholders)"
    );
    $consulta->execute(array_merge([$idCurso, $idSubcurso], $idsOrdenados));
    if (count($consulta->fetchAll()) !== count($idsOrdenados)) {
        return false;
    }

    $actualizar = bd()->prepare('UPDATE lessons SET sort_order = ? WHERE id = ? AND course_id = ?');
    foreach ($idsOrdenados as $indice => $idLeccion) {
        $actualizar->execute([$indice + 1, $idLeccion, $idCurso]);
    }
    return true;
}

function es_propietario_curso(array $curso, ?array $usuario = null): bool
{
    $usuario = $usuario ?? usuario_actual();
    if (!$usuario) {
        return false;
    }
    return es_admin_o_gestor($usuario)
        || ($usuario['role'] === 'teacher' && (int) $curso['teacher_id'] === (int) $usuario['id']);
}

function es_docente_modulo_curso(int $idCurso, ?int $idUsuario = null): bool
{
    $idUsuario = $idUsuario ?? (int) (usuario_actual()['id'] ?? 0);
    if ($idCurso < 1 || $idUsuario < 1) {
        return false;
    }
    $consulta = bd()->prepare('SELECT id FROM subcourses WHERE course_id = ? AND teacher_id = ? LIMIT 1');
    $consulta->execute([$idCurso, $idUsuario]);
    return (bool) $consulta->fetch();
}

/** Condición SQL: el docente es titular del curso o imparte al menos un módulo. */
function condicion_sql_cursos_docente(string $aliasCurso = 'c'): string
{
    return "({$aliasCurso}.teacher_id = ? OR EXISTS (
        SELECT 1 FROM subcourses sc_imp
        WHERE sc_imp.course_id = {$aliasCurso}.id AND sc_imp.teacher_id = ?
    ))";
}

function parametros_cursos_docente(int $idDocente): array
{
    return [$idDocente, $idDocente];
}

function docente_imparte_curso(array $curso, ?int $idDocente = null): bool
{
    $idDocente = $idDocente ?? (int) (usuario_actual()['id'] ?? 0);
    $idCurso = (int) ($curso['id'] ?? 0);
    if ($idCurso < 1 || $idDocente < 1) {
        return false;
    }
    if ((int) ($curso['teacher_id'] ?? 0) === $idDocente) {
        return true;
    }
    return es_docente_modulo_curso($idCurso, $idDocente);
}

/** True si el docente es titular o imparte módulo en al menos un curso. */
function docente_imparte_algun_curso(?int $idDocente = null): bool
{
    $idDocente = $idDocente ?? (int) (usuario_actual()['id'] ?? 0);
    if ($idDocente < 1) {
        return false;
    }
    $consulta = bd()->prepare(
        'SELECT 1 FROM courses c WHERE ' . condicion_sql_cursos_docente('c') . ' LIMIT 1'
    );
    $consulta->execute(parametros_cursos_docente($idDocente));
    return (bool) $consulta->fetchColumn();
}

function id_video_youtube(?string $url): ?string
{
    if (!$url || !preg_match('/(?:youtube\.com\/watch\?v=|youtu\.be\/|youtube\.com\/embed\/)([\w-]+)/', $url, $coincidencias)) {
        return null;
    }
    return $coincidencias[1];
}

function es_video_html5(?string $url): bool
{
    if (!$url) {
        return false;
    }
    $extension = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
    return in_array($extension, ['mp4', 'webm', 'ogg', 'mov'], true);
}

function tipo_video_leccion(?string $url): string
{
    if (id_video_youtube($url)) {
        return 'youtube';
    }
    if (es_video_html5($url)) {
        return 'html5';
    }
    return $url ? 'externo' : 'ninguno';
}

function leccion_esta_completada(int $idLeccion, int $idEstudiante): bool
{
    $consulta = bd()->prepare('SELECT id FROM lesson_completions WHERE lesson_id = ? AND student_id = ? LIMIT 1');
    $consulta->execute([$idLeccion, $idEstudiante]);
    return (bool) $consulta->fetch();
}

function obtener_ids_lecciones_completadas(int $idCurso, int $idEstudiante): array
{
    $consulta = bd()->prepare(
        'SELECT lc.lesson_id FROM lesson_completions lc
         JOIN lessons l ON l.id = lc.lesson_id
         WHERE l.course_id = ? AND lc.student_id = ?'
    );
    $consulta->execute([$idCurso, $idEstudiante]);
    return array_map('intval', array_column($consulta->fetchAll(), 'lesson_id'));
}

function porcentaje_progreso_curso(int $idCurso, int $idEstudiante): int
{
    $total = contar_consulta('SELECT COUNT(*) FROM lessons WHERE course_id = ?', [$idCurso]);
    if ($total === 0) {
        return 0;
    }
    $completadas = contar_consulta(
        'SELECT COUNT(*) FROM lesson_completions lc
         JOIN lessons l ON l.id = lc.lesson_id
         WHERE l.course_id = ? AND lc.student_id = ?',
        [$idCurso, $idEstudiante]
    );
    return (int) round(($completadas / $total) * 100);
}

function marcar_leccion_completada(int $idLeccion, int $idEstudiante): bool
{
    $consulta = bd()->prepare(
        'INSERT INTO lesson_completions (lesson_id, student_id) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE completed_at = CURRENT_TIMESTAMP'
    );
    $ok = $consulta->execute([$idLeccion, $idEstudiante]);
    if ($ok) {
        persistir_tiempo_video_leccion($idLeccion, $idEstudiante, segundos_requeridos_video_leccion(), true);
    }
    return $ok;
}

function segundos_requeridos_video_leccion(): int
{
    return 600;
}

function formatear_duracion_segundos(int $segundos): string
{
    $segundos = max(0, $segundos);
    $mins = intdiv($segundos, 60);
    $secs = $segundos % 60;
    return $mins . ':' . str_pad((string) $secs, 2, '0', STR_PAD_LEFT);
}

function persistir_tiempo_video_leccion(int $idLeccion, int $idEstudiante, int $segundos, bool $marcarRequisito = false): void
{
    $requerido = segundos_requeridos_video_leccion();
    $segundos = max(0, $segundos);
    if ($segundos < 1 && !$marcarRequisito) {
        return;
    }
    try {
        if ($marcarRequisito) {
            $consulta = bd()->prepare(
                'INSERT INTO lesson_watch_progress (lesson_id, student_id, seconds_watched, reached_required_at)
                 VALUES (?, ?, ?, CURRENT_TIMESTAMP)
                 ON DUPLICATE KEY UPDATE
                    seconds_watched = GREATEST(seconds_watched, VALUES(seconds_watched)),
                    reached_required_at = COALESCE(reached_required_at, CURRENT_TIMESTAMP)'
            );
            $consulta->execute([$idLeccion, $idEstudiante, $requerido]);
            return;
        }
        $consulta = bd()->prepare(
            'INSERT INTO lesson_watch_progress (lesson_id, student_id, seconds_watched, reached_required_at)
             VALUES (?, ?, ?, IF(? >= ?, CURRENT_TIMESTAMP, NULL))
             ON DUPLICATE KEY UPDATE
                seconds_watched = LEAST(seconds_watched + VALUES(seconds_watched), 86400),
                reached_required_at = IF(
                    reached_required_at IS NOT NULL,
                    reached_required_at,
                    IF(seconds_watched >= ?, CURRENT_TIMESTAMP, NULL)
                )'
        );
        $consulta->execute([
            $idLeccion,
            $idEstudiante,
            $segundos,
            $segundos,
            $requerido,
            $requerido,
        ]);
    } catch (PDOException $e) {
        error_log('No se pudo guardar el tiempo de video de la lección ' . $idLeccion . ': ' . $e->getMessage());
    }
}

function obtener_seguimiento_leccion(int $idLeccion, int $idCurso): array
{
    try {
        $consulta = bd()->prepare(
            'SELECT u.id, u.name, u.email,
                    lc.completed_at,
                    wp.seconds_watched,
                    wp.reached_required_at
             FROM enrollments e
             JOIN users u ON u.id = e.student_id
             LEFT JOIN lesson_completions lc ON lc.lesson_id = ? AND lc.student_id = u.id
             LEFT JOIN lesson_watch_progress wp ON wp.lesson_id = ? AND wp.student_id = u.id
             WHERE e.course_id = ? AND e.status = "active"
             ORDER BY u.name'
        );
        $consulta->execute([$idLeccion, $idLeccion, $idCurso]);
        return $consulta->fetchAll();
    } catch (PDOException $e) {
        error_log('No se pudo leer el seguimiento de la lección ' . $idLeccion . ': ' . $e->getMessage());
        return [];
    }
}

function resumen_seguimiento_lecciones_curso(int $idCurso): array
{
    try {
        $consulta = bd()->prepare(
            'SELECT l.id,
                    COUNT(DISTINCT lc.student_id) AS completadas,
                    COUNT(DISTINCT CASE
                        WHEN wp.reached_required_at IS NOT NULL OR lc.id IS NOT NULL
                        THEN e.student_id
                    END) AS diez_minutos
             FROM lessons l
             LEFT JOIN enrollments e ON e.course_id = l.course_id AND e.status = "active"
             LEFT JOIN lesson_completions lc ON lc.lesson_id = l.id AND lc.student_id = e.student_id
             LEFT JOIN lesson_watch_progress wp ON wp.lesson_id = l.id AND wp.student_id = e.student_id
             WHERE l.course_id = ?
             GROUP BY l.id'
        );
        $consulta->execute([$idCurso]);
        $filas = [];
        foreach ($consulta->fetchAll() as $fila) {
            $filas[(int) $fila['id']] = [
                'completadas' => (int) $fila['completadas'],
                'diez_minutos' => (int) $fila['diez_minutos'],
            ];
        }
        return $filas;
    } catch (PDOException $e) {
        return [];
    }
}

function url_asistencia_sesion_curso(int $idCurso, array $query = []): string
{
    $parametros = array_merge(['id' => $idCurso, 'pestaña' => 'asistencia-sesion'], $query);
    return URL_APP . '/curso.php?' . http_build_query($parametros);
}

function reporte_asistencia_sesiones_curso(int $idCurso, ?int $idModulo = null): array
{
    $consulta = bd()->prepare(
        'SELECT u.id, u.name, u.email
         FROM enrollments e
         JOIN users u ON u.id = e.student_id
         WHERE e.course_id = ? AND e.status = "active"
         ORDER BY u.name'
    );
    $consulta->execute([$idCurso]);
    $estudiantes = $consulta->fetchAll();

    $lecciones = obtener_lecciones_curso($idCurso);
    if ($idModulo !== null && $idModulo > 0) {
        $lecciones = array_values(array_filter(
            $lecciones,
            static function (array $leccion) use ($idModulo): bool {
                return (int) ($leccion['subcourse_id'] ?? 0) === $idModulo;
            }
        ));
    }

    $idsLecciones = array_map(static function (array $leccion): int {
        return (int) $leccion['id'];
    }, $lecciones);

    $watch = [];
    $completadas = [];
    if ($idsLecciones) {
        $marcadores = implode(',', array_fill(0, count($idsLecciones), '?'));
        try {
            $consulta = bd()->prepare(
                "SELECT lesson_id, student_id, seconds_watched, reached_required_at
                 FROM lesson_watch_progress
                 WHERE lesson_id IN ($marcadores)"
            );
            $consulta->execute($idsLecciones);
            foreach ($consulta->fetchAll() as $fila) {
                $watch[(int) $fila['student_id']][(int) $fila['lesson_id']] = $fila;
            }
            $consulta = bd()->prepare(
                "SELECT lesson_id, student_id, completed_at
                 FROM lesson_completions
                 WHERE lesson_id IN ($marcadores)"
            );
            $consulta->execute($idsLecciones);
            foreach ($consulta->fetchAll() as $fila) {
                $completadas[(int) $fila['student_id']][(int) $fila['lesson_id']] = $fila;
            }
        } catch (PDOException $e) {
            error_log('No se pudo leer asistencia por sesión del curso ' . $idCurso . ': ' . $e->getMessage());
        }
    }

    $porSesion = [];
    foreach ($lecciones as $leccion) {
        $porSesion[(int) $leccion['id']] = [
            'asistieron' => 0,
            'completaron' => 0,
            'diez_min' => 0,
        ];
    }

    $celdas = [];
    $totalAsistencias = 0;
    $estudiantesSalida = [];
    foreach ($estudiantes as $estudiante) {
        $idEstudiante = (int) $estudiante['id'];
        $asistidas = 0;
        foreach ($lecciones as $leccion) {
            $idLeccion = (int) $leccion['id'];
            $progreso = $watch[$idEstudiante][$idLeccion] ?? [];
            $cierre = $completadas[$idEstudiante][$idLeccion] ?? [];
            $completada = !empty($cierre['completed_at']);
            $diezMin = !empty($progreso['reached_required_at']) || $completada;
            $asistio = $diezMin;
            if ($asistio) {
                $asistidas++;
                $totalAsistencias++;
                $porSesion[$idLeccion]['asistieron']++;
            }
            if ($diezMin) {
                $porSesion[$idLeccion]['diez_min']++;
            }
            if ($completada) {
                $porSesion[$idLeccion]['completaron']++;
            }
            $celdas[$idEstudiante][$idLeccion] = [
                'seconds_watched' => (int) ($progreso['seconds_watched'] ?? 0),
                'reached_required_at' => $progreso['reached_required_at'] ?? null,
                'completed_at' => $cierre['completed_at'] ?? null,
                'asistio' => $asistio,
                'completada' => $completada,
                'diez_min' => $diezMin,
            ];
        }
        $estudiante['sesiones_asistidas'] = $asistidas;
        $estudiantesSalida[] = $estudiante;
    }

    $totalEstudiantes = count($estudiantesSalida);
    $totalSesiones = count($lecciones);
    $totalCeldas = $totalEstudiantes * $totalSesiones;

    return [
        'estudiantes' => $estudiantesSalida,
        'lecciones' => $lecciones,
        'celdas' => $celdas,
        'por_sesion' => $porSesion,
        'total_estudiantes' => $totalEstudiantes,
        'total_sesiones' => $totalSesiones,
        'asistencias' => $totalAsistencias,
        'porcentaje' => $totalCeldas > 0 ? (int) round(($totalAsistencias / $totalCeldas) * 100) : 0,
        'requerido' => segundos_requeridos_video_leccion(),
    ];
}

function generar_token_inscripcion(): string
{
    return bin2hex(random_bytes(16));
}

function generar_codigo_curso_unico(): string
{
    do {
        $codigo = 'CDA-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        $consulta = bd()->prepare('SELECT id FROM courses WHERE code = ? LIMIT 1');
        $consulta->execute([$codigo]);
    } while ($consulta->fetch());
    return $codigo;
}

function obtener_curso_por_token_inscripcion(string $token): ?array
{
    $token = trim($token);
    if ($token === '') {
        return null;
    }
    $consulta = bd()->prepare(
        'SELECT c.*, cat.name AS category_name, u.name AS teacher_name
         FROM courses c
         LEFT JOIN categories cat ON cat.id = c.category_id
         JOIN users u ON u.id = c.teacher_id
         WHERE c.enrollment_token = ? LIMIT 1'
    );
    $consulta->execute([$token]);
    $curso = $consulta->fetch();
    return $curso ?: null;
}

function asegurar_token_inscripcion_curso(int $idCurso): string
{
    $consulta = bd()->prepare('SELECT enrollment_token FROM courses WHERE id = ?');
    $consulta->execute([$idCurso]);
    $token = $consulta->fetchColumn();
    if ($token) {
        return $token;
    }
    $token = generar_token_inscripcion();
    $actualizar = bd()->prepare('UPDATE courses SET enrollment_token = ? WHERE id = ?');
    $actualizar->execute([$token, $idCurso]);
    return $token;
}

function url_inscripcion_curso(array $curso): string
{
    $token = $curso['enrollment_token'] ?? '';
    if ($token === '') {
        $token = asegurar_token_inscripcion_curso((int) $curso['id']);
    }
    return URL_INSCRIPCION_CURSO . '?token=' . urlencode($token);
}

function parsear_seccion_curso(): array
{
    $crudo = (string) ($_GET['id'] ?? $_POST['id'] ?? '');
    if (preg_match('/^(\d+)\/asistencia\/?$/', $crudo, $coincidencias)) {
        return [(int) $coincidencias[1], 'asistencia'];
    }
    return [(int) $crudo, 'curso'];
}

function url_asistencia_curso(int $idCurso, array $query = []): string
{
    $parametros = array_merge(['id' => $idCurso, 'pestaña' => 'asistencia'], $query);
    return URL_APP . '/curso.php?' . http_build_query($parametros);
}

function inscribir_estudiante_en_curso(int $idCurso, int $idEstudiante): bool
{
    $consulta = bd()->prepare(
        'INSERT INTO enrollments (course_id, student_id, status) VALUES (?, ?, "active")
         ON DUPLICATE KEY UPDATE status = "active"'
    );
    return $consulta->execute([$idCurso, $idEstudiante]);
}

function puede_matricular_manual(?array $usuario = null): bool
{
    return es_admin_o_gestor($usuario ?? usuario_real());
}

function estudiantes_disponibles_para_matricular(int $idCurso): array
{
    $consulta = bd()->prepare(
        'SELECT u.id, u.name, u.email
         FROM users u
         WHERE u.role = "student" AND u.status = 1
           AND NOT EXISTS (
               SELECT 1 FROM enrollments e
               WHERE e.course_id = ? AND e.student_id = u.id AND e.status = "active"
           )
         ORDER BY u.name'
    );
    $consulta->execute([$idCurso]);
    return $consulta->fetchAll();
}

function descripcion_lista_curso(array $curso, int $limite = 120): string
{
    $breve = trim((string) ($curso['short_description'] ?? ''));
    if ($breve !== '') {
        return $breve;
    }
    return mb_strimwidth(strip_tags((string) ($curso['description'] ?? '')), 0, $limite, '…');
}

function intentar_inscripcion_curso(array $curso, string $clave = ''): array
{
    $usuario = usuario_actual();
    if (!$usuario || $usuario['role'] !== 'student') {
        return ['tipo' => 'danger', 'mensaje' => 'Solo los estudiantes pueden inscribirse.'];
    }
    if (($curso['status'] ?? '') !== 'published') {
        return ['tipo' => 'warning', 'mensaje' => 'Este curso aún no está publicado.'];
    }
    $tipo = $curso['enrollment_type'] ?? 'public';
    if ($tipo === 'url') {
        return ['tipo' => 'info', 'mensaje' => 'Este curso es privado. Solo puedes inscribirte con el enlace de inscripción.'];
    }
    if (!inscripcion_abierta($curso)) {
        return ['tipo' => 'danger', 'mensaje' => 'El plazo de inscripción para este curso ha finalizado.'];
    }
    if (esta_matriculado((int) $curso['id'], (int) $usuario['id'])) {
        return ['tipo' => 'info', 'mensaje' => 'Ya estás inscrito en este curso.'];
    }
    if ($tipo === 'password') {
        if ($clave === '' || empty($curso['enrollment_password']) || !password_verify($clave, $curso['enrollment_password'])) {
            return ['tipo' => 'danger', 'mensaje' => 'Contraseña de inscripción incorrecta.'];
        }
    }
    inscribir_estudiante_en_curso((int) $curso['id'], (int) $usuario['id']);
    return ['tipo' => 'success', 'mensaje' => 'Te has inscrito en «' . $curso['title'] . '».'];
}

function inscripcion_abierta(array $curso): bool
{
    $fecha = $curso['enrollment_deadline'] ?? null;
    if (!$fecha) {
        return true;
    }
    return strtotime($fecha) >= strtotime(date('Y-m-d'));
}

function fecha_para_input(?string $fecha): string
{
    if (!$fecha) {
        return '';
    }
    $marca = strtotime($fecha);
    return $marca ? date('Y-m-d', $marca) : '';
}

function etiqueta_metodo_inscripcion(string $tipo): string
{
    switch ($tipo) {
        case 'public': return 'Público';
        case 'password': return 'Con contraseña';
        case 'url': return 'Privado (URL)';
        default: return $tipo;
    }
}

function insignia_metodo_inscripcion(string $tipo): string
{
    switch ($tipo) {
        case 'public': $clase = 'bg-success'; break;
        case 'password': $clase = 'bg-warning text-dark'; break;
        case 'url': $clase = 'bg-dark'; break;
        default: $clase = 'bg-secondary';
    }
    return '<span class="badge ' . $clase . '">' . escapar(etiqueta_metodo_inscripcion($tipo)) . '</span>';
}

function reiniciar_tiempo_video_leccion(int $idLeccion): void
{
    if (!isset($_SESSION['tiempo_video_leccion'])) {
        $_SESSION['tiempo_video_leccion'] = [];
    }
    $_SESSION['tiempo_video_leccion'][$idLeccion] = 0;
}

function obtener_tiempo_video_leccion(int $idLeccion): int
{
    return (int) ($_SESSION['tiempo_video_leccion'][$idLeccion] ?? 0);
}

function registrar_tiempo_video_leccion(int $idLeccion, int $segundos): int
{
    if ($segundos < 1 || $segundos > 120) {
        return obtener_tiempo_video_leccion($idLeccion);
    }
    if (!isset($_SESSION['tiempo_video_leccion'])) {
        $_SESSION['tiempo_video_leccion'] = [];
    }
    $total = min(86400, obtener_tiempo_video_leccion($idLeccion) + $segundos);
    $_SESSION['tiempo_video_leccion'][$idLeccion] = $total;
    $usuario = usuario_actual();
    $idEstudiante = ($usuario && ($usuario['role'] ?? '') === 'student') ? (int) $usuario['id'] : 0;
    liberar_sesion();
    if ($idEstudiante > 0) {
        persistir_tiempo_video_leccion($idLeccion, $idEstudiante, $segundos);
    }
    return $total;
}

function etiqueta_asistencia(string $estado): string
{
    switch ($estado) {
        case 'present': return 'Presente';
        case 'absent': return 'Ausente';
        case 'late': return 'Tarde';
        case 'excused': return 'Justificado';
        default: return $estado;
    }
}

function insignia_asistencia(string $estado): string
{
    switch ($estado) {
        case 'present': $clase = 'bg-success'; break;
        case 'absent': $clase = 'bg-danger'; break;
        case 'late': $clase = 'bg-warning text-dark'; break;
        case 'excused': $clase = 'bg-info text-dark'; break;
        default: $clase = 'bg-secondary';
    }
    return '<span class="badge ' . $clase . '">' . escapar(etiqueta_asistencia($estado)) . '</span>';
}

function estados_asistencia(): array
{
    return ['present', 'absent', 'late', 'excused'];
}

function puede_gestionar_asistencia(array $curso, ?array $usuario = null): bool
{
    return es_propietario_curso($curso, $usuario);
}

function cursos_para_asistencia(array $usuario): array
{
    if (es_admin_o_gestor($usuario)) {
        $consulta = bd()->query('SELECT id, title, code FROM courses ORDER BY title');
        return $consulta->fetchAll();
    }
    if ($usuario['role'] === 'teacher') {
        if (!docente_imparte_algun_curso((int) $usuario['id'])) {
            return [];
        }
        $consulta = bd()->query('SELECT id, title, code FROM courses ORDER BY title');
        return $consulta->fetchAll();
    }
    $consulta = bd()->prepare(
        'SELECT c.id, c.title, c.code
         FROM courses c
         JOIN enrollments e ON e.course_id = c.id
         WHERE e.student_id = ? AND e.status = "active"
         ORDER BY c.title'
    );
    $consulta->execute([$usuario['id']]);
    return $consulta->fetchAll();
}

function estudiantes_activos_curso(int $idCurso): array
{
    $consulta = bd()->prepare(
        'SELECT u.id, u.name, u.email, u.avatar
         FROM enrollments e
         JOIN users u ON u.id = e.student_id
         WHERE e.course_id = ? AND e.status = "active"
         ORDER BY u.name'
    );
    $consulta->execute([$idCurso]);
    return $consulta->fetchAll();
}

function asistencias_por_fecha(int $idCurso, string $fecha): array
{
    $consulta = bd()->prepare(
        'SELECT student_id, status FROM attendances WHERE course_id = ? AND attendance_date = ?'
    );
    $consulta->execute([$idCurso, $fecha]);
    $mapa = [];
    foreach ($consulta->fetchAll() as $fila) {
        $mapa[(int) $fila['student_id']] = $fila['status'];
    }
    return $mapa;
}

function guardar_asistencias(int $idCurso, string $fecha, array $estados, int $registradoPor): int
{
    $permitidos = estudiantes_activos_curso($idCurso);
    $idsValidos = array_map('intval', array_column($permitidos, 'id'));
    $guardar = bd()->prepare(
        'INSERT INTO attendances (course_id, student_id, attendance_date, status, recorded_by)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE status = VALUES(status), recorded_by = VALUES(recorded_by)'
    );
    $guardados = 0;
    foreach ($estados as $idEstudiante => $estado) {
        $idEstudiante = (int) $idEstudiante;
        if (!in_array($idEstudiante, $idsValidos, true) || !in_array($estado, estados_asistencia(), true)) {
            continue;
        }
        $guardar->execute([$idCurso, $idEstudiante, $fecha, $estado, $registradoPor]);
        $guardados++;
    }
    return $guardados;
}

function eliminar_asistencias_fecha(int $idCurso, string $fecha): int
{
    $consulta = bd()->prepare('DELETE FROM attendances WHERE course_id = ? AND attendance_date = ?');
    $consulta->execute([$idCurso, $fecha]);
    return $consulta->rowCount();
}

function reporte_asistencia_estudiantes(int $idCurso, string $desde, string $hasta): array
{
    $consulta = bd()->prepare(
        'SELECT u.id, u.name, u.email, u.avatar,
                COUNT(a.id) AS total,
                SUM(a.status = "present") AS presentes,
                SUM(a.status = "absent") AS ausentes,
                SUM(a.status = "late") AS tardes,
                SUM(a.status = "excused") AS justificados
         FROM enrollments e
         JOIN users u ON u.id = e.student_id
         LEFT JOIN attendances a ON a.student_id = u.id AND a.course_id = e.course_id
              AND a.attendance_date BETWEEN ? AND ?
         WHERE e.course_id = ? AND e.status = "active"
         GROUP BY u.id, u.name, u.email, u.avatar
         ORDER BY u.name'
    );
    $consulta->execute([$desde, $hasta, $idCurso]);
    return $consulta->fetchAll();
}

function reporte_asistencia_fechas(int $idCurso, string $desde, string $hasta): array
{
    $consulta = bd()->prepare(
        'SELECT attendance_date,
                COUNT(*) AS total,
                SUM(status = "present") AS presentes,
                SUM(status = "absent") AS ausentes,
                SUM(status = "late") AS tardes,
                SUM(status = "excused") AS justificados
         FROM attendances
         WHERE course_id = ? AND attendance_date BETWEEN ? AND ?
         GROUP BY attendance_date
         ORDER BY attendance_date DESC'
    );
    $consulta->execute([$idCurso, $desde, $hasta]);
    return $consulta->fetchAll();
}

function reporte_asistencia_fechas_todas(int $idCurso): array
{
    $consulta = bd()->prepare(
        'SELECT attendance_date,
                COUNT(*) AS total,
                SUM(status = "present") AS presentes,
                SUM(status = "absent") AS ausentes,
                SUM(status = "late") AS tardes,
                SUM(status = "excused") AS justificados
         FROM attendances
         WHERE course_id = ?
         GROUP BY attendance_date
         ORDER BY attendance_date DESC'
    );
    $consulta->execute([$idCurso]);
    return $consulta->fetchAll();
}

function reporte_asistencia_propia(int $idEstudiante, int $idCurso, string $desde, string $hasta): array
{
    $consulta = bd()->prepare(
        'SELECT attendance_date, status
         FROM attendances
         WHERE student_id = ? AND course_id = ? AND attendance_date BETWEEN ? AND ?
         ORDER BY attendance_date DESC'
    );
    $consulta->execute([$idEstudiante, $idCurso, $desde, $hasta]);
    return $consulta->fetchAll();
}

function asistencias_estudiante(int $idEstudiante): array
{
    $consulta = bd()->prepare(
        'SELECT a.attendance_date, a.status, c.title AS course_title, c.code AS course_code, c.id AS course_id
         FROM attendances a
         JOIN courses c ON c.id = a.course_id
         JOIN enrollments e ON e.course_id = a.course_id AND e.student_id = a.student_id AND e.status = "active"
         WHERE a.student_id = ?
         ORDER BY a.attendance_date DESC, c.title'
    );
    $consulta->execute([$idEstudiante]);
    return $consulta->fetchAll();
}

function asistencias_estudiante_curso(int $idEstudiante, int $idCurso): array
{
    $consulta = bd()->prepare(
        'SELECT attendance_date, status
         FROM attendances
         WHERE student_id = ? AND course_id = ?
         ORDER BY attendance_date DESC'
    );
    $consulta->execute([$idEstudiante, $idCurso]);
    return $consulta->fetchAll();
}

function asegurar_tabla_asistencias(): bool
{
    try {
        bd()->query('SELECT 1 FROM attendances LIMIT 1');
        return true;
    } catch (PDOException $e) {
        require_once __DIR__ . '/gestor_bd.php';
        $migracion = GestorBd::ejecutarMigracion('009_asistencias.sql');
        return !empty($migracion['exito']);
    }
}

function resumen_desde_fechas(array $reporteFechas): array
{
    $resumen = [
        'sesiones' => count($reporteFechas),
        'presentes' => 0,
        'ausentes' => 0,
        'tardes' => 0,
        'justificados' => 0,
        'promedio' => 0,
    ];
    foreach ($reporteFechas as $fila) {
        $resumen['presentes'] += (int) $fila['presentes'];
        $resumen['ausentes'] += (int) $fila['ausentes'];
        $resumen['tardes'] += (int) $fila['tardes'];
        $resumen['justificados'] += (int) $fila['justificados'];
    }
    $total = $resumen['presentes'] + $resumen['ausentes'] + $resumen['tardes'] + $resumen['justificados'];
    $resumen['promedio'] = porcentaje_asistencia(
        $resumen['presentes'],
        $resumen['tardes'],
        $resumen['justificados'],
        $total
    );
    return $resumen;
}

function resumen_asistencias(array $registros): array
{
    $resumen = [
        'sesiones' => count($registros),
        'presentes' => 0,
        'ausentes' => 0,
        'tardes' => 0,
        'justificados' => 0,
        'promedio' => 0,
    ];
    foreach ($registros as $fila) {
        if ($fila['status'] === 'present') {
            $resumen['presentes']++;
        } elseif ($fila['status'] === 'absent') {
            $resumen['ausentes']++;
        } elseif ($fila['status'] === 'late') {
            $resumen['tardes']++;
        } else {
            $resumen['justificados']++;
        }
    }
    $resumen['promedio'] = porcentaje_asistencia(
        $resumen['presentes'],
        $resumen['tardes'],
        $resumen['justificados'],
        $resumen['sesiones']
    );
    return $resumen;
}

function porcentaje_asistencia(int $presentes, int $tardes, int $justificados, int $total): int
{
    if ($total <= 0) {
        return 0;
    }
    return (int) round((($presentes + $tardes + $justificados) / $total) * 100);
}

function fecha_asistencia_valida(?string $fecha): ?string
{
    if (!$fecha) {
        return null;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $fecha);
    if (!$dt || $dt->format('Y-m-d') !== $fecha) {
        return null;
    }
    return $fecha;
}

function contar_consulta(string $sql, array $parametros = []): int
{
    $consulta = bd()->prepare($sql);
    $consulta->execute($parametros);
    return (int) $consulta->fetchColumn();
}

function iniciales(string $nombre): string
{
    $partes = preg_split('/\s+/', trim($nombre));
    $letras = '';
    foreach (array_slice($partes, 0, 2) as $parte) {
        $letras .= mb_strtoupper(mb_substr($parte, 0, 1));
    }
    return $letras ?: '?';
}

function url_avatar_usuario(?string $avatar): ?string
{
    if (!$avatar) {
        return null;
    }
    $ruta = RUTA_SUBIDAS . '/' . ltrim($avatar, '/');
    if (!is_file($ruta)) {
        return null;
    }
    return url_documento_publico($avatar);
}

function renderizar_avatar_usuario(array $usuario, int $size = 40, string $clasesExtra = ''): string
{
    $nombre = is_string($usuario['name'] ?? null) ? $usuario['name'] : '';
    $avatar = $usuario['avatar'] ?? null;
    $url = url_avatar_usuario(is_string($avatar) ? $avatar : null);
    $fontSize = max(0.65, round($size / 28, 2));
    $style = 'width:' . $size . 'px;height:' . $size . 'px;font-size:' . $fontSize . 'rem;';
    $clases = trim('user-avatar ' . $clasesExtra);

    if ($url) {
        return '<span class="' . escapar($clases) . ' user-avatar-photo" style="' . escapar($style) . '">'
            . '<img src="' . escapar($url) . '" alt="' . escapar($nombre) . '">'
            . '</span>';
    }

    return '<span class="' . escapar($clases) . '" style="' . escapar($style) . '">' . escapar(iniciales($nombre)) . '</span>';
}

function sincronizar_sesion_usuario(int $idUsuario): void
{
    if (!esta_logueado() || (int) ($_SESSION['usuario']['id'] ?? 0) !== $idUsuario) {
        return;
    }
    $stmt = bd()->prepare('SELECT id, name, email, role, avatar, bio, status, created_at FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$idUsuario]);
    $usuario = $stmt->fetch();
    if ($usuario) {
        try {
            $flag = bd()->prepare('SELECT must_change_password FROM users WHERE id = ? LIMIT 1');
            $flag->execute([$idUsuario]);
            $usuario['must_change_password'] = (int) $flag->fetchColumn();
        } catch (PDOException $e) {
            $usuario['must_change_password'] = 0;
        }
        $_SESSION['usuario'] = $usuario;
    }
}

function subir_archivo(array $archivo, string $subcarpeta = 'archivos'): ?string
{
    if (($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return null;
    }
    $directorio = RUTA_SUBIDAS . '/' . $subcarpeta;
    if (!is_dir($directorio)) {
        mkdir($directorio, 0755, true);
    }
    $extension = strtolower(pathinfo($archivo['name'], PATHINFO_EXTENSION));
    $permitidas = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'txt', 'zip'];
    if (!in_array($extension, $permitidas, true)) {
        return null;
    }
    $nombreArchivo = uniqid('f_', true) . '.' . $extension;
    $destino = $directorio . '/' . $nombreArchivo;
    if (!move_uploaded_file($archivo['tmp_name'], $destino)) {
        return null;
    }
    return $subcarpeta . '/' . $nombreArchivo;
}

function eliminar_archivo_subida(?string $rutaRelativa): void
{
    if (!$rutaRelativa) {
        return;
    }
    $ruta = RUTA_SUBIDAS . '/' . ltrim($rutaRelativa, '/');
    if (is_file($ruta)) {
        @unlink($ruta);
    }
}

function url_documento_publico(string $rutaRelativa): string
{
    return URL_SUBIDAS . '/' . ltrim($rutaRelativa, '/');
}

function limpiar_archivos_curso(int $idCurso): void
{
    $curso = obtener_curso($idCurso);
    if ($curso && !empty($curso['document_path'])) {
        eliminar_archivo_subida($curso['document_path']);
    }
    $consulta = bd()->prepare('SELECT attachment FROM lessons WHERE course_id = ? AND attachment IS NOT NULL AND attachment != ""');
    $consulta->execute([$idCurso]);
    foreach ($consulta->fetchAll() as $fila) {
        eliminar_archivo_subida($fila['attachment']);
    }
}

function renderizar_vista_previa_documento(?string $rutaRelativa, string $titulo = 'Documento adjunto'): string
{
    if (!$rutaRelativa) {
        return '';
    }

    $url = url_documento_publico($rutaRelativa);
    $extension = strtolower(pathinfo($rutaRelativa, PATHINFO_EXTENSION));
    $nombre = basename($rutaRelativa);

    $html = '<div class="doc-preview-panel mb-4">';
    $html .= '<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">';
    $html .= '<h3 class="h6 mb-0"><i class="bi bi-file-earmark-text me-1"></i>' . escapar($titulo) . '</h3>';
    $html .= '<a href="' . escapar($url) . '" target="_blank" class="btn btn-sm btn-outline-secondary"><i class="bi bi-download me-1"></i>Descargar</a>';
    $html .= '</div>';

    if (in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
        $html .= '<img src="' . escapar($url) . '" class="doc-preview-image img-fluid rounded border" alt="' . escapar($nombre) . '">';
    } elseif ($extension === 'pdf') {
        $html .= '<div class="doc-preview-frame ratio ratio-4x3 rounded overflow-hidden border"><iframe src="' . escapar($url) . '#navpanes=0" title="' . escapar($titulo) . '"></iframe></div>';
    } elseif ($extension === 'txt') {
        $rutaLocal = RUTA_SUBIDAS . '/' . ltrim($rutaRelativa, '/');
        $texto = (is_file($rutaLocal) && filesize($rutaLocal) <= 512000) ? file_get_contents($rutaLocal) : false;
        if ($texto !== false && $texto !== '') {
            $html .= '<pre class="doc-preview-text p-3 bg-light border rounded mb-0">' . escapar($texto) . '</pre>';
        } else {
            $html .= '<p class="text-muted small mb-0">Archivo de texto disponible para descarga.</p>';
        }
    } elseif (in_array($extension, ['doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx'], true)) {
        $embed = 'https://view.officeapps.live.com/op/embed.aspx?src=' . rawurlencode($url);
        $html .= '<div class="doc-preview-frame ratio ratio-4x3 rounded overflow-hidden border"><iframe src="' . escapar($embed) . '" title="' . escapar($titulo) . '"></iframe></div>';
        $html .= '<p class="small text-muted mt-2 mb-0">Si la vista previa no carga, usa el botón Descargar.</p>';
    } else {
        $html .= '<div class="alert alert-light border mb-0"><i class="bi bi-file-earmark me-1"></i>' . escapar($nombre) . ' — descarga el archivo para abrirlo.</div>';
    }

    $html .= '</div>';
    return $html;
}
