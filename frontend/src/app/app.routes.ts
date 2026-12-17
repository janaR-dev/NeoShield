import { Routes } from '@angular/router';
import { authGuard, permissionGuard } from './core/auth.guard';

export const routes: Routes = [
  {
    path: 'login',
    loadComponent: () => import('./pages/login.component').then((m) => m.LoginComponent),
  },
  {
    path: '',
    canActivate: [authGuard],
    loadComponent: () => import('./pages/shell.component').then((m) => m.ShellComponent),
    children: [
      { path: '', pathMatch: 'full', redirectTo: 'dashboard' },
      {
        path: 'dashboard',
        canActivate: [permissionGuard],
        data: { permission: 'dashboard.read' },
        loadComponent: () => import('./pages/dashboard.component').then((m) => m.DashboardComponent),
      },
      {
        path: 'patients',
        canActivate: [permissionGuard],
        data: { permission: 'patients.read' },
        loadComponent: () => import('./pages/patients.component').then((m) => m.PatientsComponent),
      },
      {
        path: 'patients/:id',
        canActivate: [permissionGuard],
        data: { permission: 'patients.read' },
        loadComponent: () => import('./pages/patient-detail.component').then((m) => m.PatientDetailComponent),
      },
      {
        path: 'labs',
        canActivate: [permissionGuard],
        data: { permission: 'labs.read' },
        loadComponent: () => import('./pages/labs.component').then((m) => m.LabsComponent),
      },
      {
        path: 'documentation',
        canActivate: [permissionGuard],
        data: { permission: 'observations.read' },
        loadComponent: () => import('./pages/documentation.component').then((m) => m.DocumentationComponent),
      },
      {
        path: 'surveillance',
        canActivate: [permissionGuard],
        data: { permission: 'surveillance.read' },
        loadComponent: () => import('./pages/surveillance.component').then((m) => m.SurveillanceComponent),
      },
      {
        path: 'prevention',
        canActivate: [permissionGuard],
        data: { permission: 'prevention.read' },
        loadComponent: () => import('./pages/prevention.component').then((m) => m.PreventionComponent),
      },
      {
        path: 'alerts',
        canActivate: [permissionGuard],
        data: { permission: 'alerts.read' },
        loadComponent: () => import('./pages/alerts.component').then((m) => m.AlertsComponent),
      },
      {
        path: 'alerts/:id',
        canActivate: [permissionGuard],
        data: { permission: 'alerts.read' },
        loadComponent: () => import('./pages/alert-detail.component').then((m) => m.AlertDetailComponent),
      },
      {
        path: 'investigations',
        canActivate: [permissionGuard],
        data: { permission: 'investigations.read' },
        loadComponent: () => import('./pages/investigations.component').then((m) => m.InvestigationsComponent),
      },
      {
        path: 'investigations/:id',
        canActivate: [permissionGuard],
        data: { permission: 'investigations.read' },
        loadComponent: () => import('./pages/investigation-detail.component').then((m) => m.InvestigationDetailComponent),
      },
      {
        path: 'ai-analytics',
        canActivate: [permissionGuard],
        data: { permission: 'ai.read' },
        loadComponent: () => import('./pages/ai-analytics.component').then((m) => m.AiAnalyticsComponent),
      },
      {
        path: 'reports',
        canActivate: [permissionGuard],
        data: { permission: 'reports.read' },
        loadComponent: () => import('./pages/reports.component').then((m) => m.ReportsComponent),
      },
      {
        path: 'admin',
        canActivate: [authGuard],
        loadComponent: () => import('./pages/admin.component').then((m) => m.AdminComponent),
      },
      {
        path: 'settings',
        canActivate: [permissionGuard],
        loadComponent: () => import('./pages/settings.component').then((m) => m.SettingsComponent),
      },
    ],
  },
  { path: '**', redirectTo: 'dashboard' },
];
