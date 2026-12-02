import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { AuthService } from '../services/auth.service';

export const roleGuard: CanActivateFn = (route, state) => {
  const authService = inject(AuthService);
  const router = inject(Router);

  if (!authService.isAuthenticated()) {
    router.navigate(['/login']);
    return false;
  }

  // Sesión con token pero sin perfil activo (multi-rol que hizo login y abrió
  // otra URL/pestaña antes de elegir perfil): AppComponent solo dibuja el
  // layout con menú lateral si hay token Y rol activo — sin esto la pantalla
  // renderiza "pelada", sin menú y con X-Active-Role vacío en cada request.
  if (!authService.getActiveRole()) {
    const roles = authService.getAllRoles();
    if (roles.length === 1) {
      authService.setActiveRole(roles[0]);
    } else {
      authService.logout();
      router.navigate(['/login'], { queryParams: { returnTo: state.url } });
      return false;
    }
  }

  // RBAC Fase 2 (docs/specs/rbac-fase2-enforcement.md): data['permission']
  // reemplaza data['roles'] — el gate compara contra el catálogo
  // paramétrico (vía AuthService.hasPermission) en vez de una lista de
  // roles hardcodeada acá.
  const permission = route.data['permission'] as string;

  if (authService.hasPermission(permission)) {
    return true;
  }

  // Redirect to appropriate home if not authorized for this specific route
  const role = authService.getActiveRole();
  if (role === 'cliente') {
    // 2026-12-02: Mis Cargas oculta al cliente (permiso client-upload
    // revocado) — su inicio es Mis Créditos.
    router.navigate(['/creditos']);
  } else if (role === 'coordinador_comercial') {
    router.navigate(['/solicitudes-credito']);
  } else if (role === 'ingeniero') {
    router.navigate(['/informes-tecnicos']);
  } else if (role === 'oficial_cumplimiento') {
    // SCRUM-128: el trabajo del Oficial de Cumplimiento ya no ocurre
    // dentro de /creditos — vive en la bandeja dedicada.
    router.navigate(['/listas-sarlaft']);
  } else if (['comite_credito', 'tesoreria'].includes(role || '')) {
    router.navigate(['/creditos']);
  } else if (authService.hasPermission('dashboard')) {
    router.navigate(['/dashboard']);
  } else {
    // RBAC Fase 2: antes se asumía /dashboard a ciegas acá — correcto
    // para los 10 roles originales (los únicos que caían a este 'else'
    // siempre tenían el permiso 'dashboard'), pero un rol NUEVO sin ese
    // permiso quedaba en un loop de redirect infinito. /sin-acceso no
    // requiere ningún permiso, siempre es un destino seguro.
    router.navigate(['/sin-acceso']);
  }

  return false;
};
