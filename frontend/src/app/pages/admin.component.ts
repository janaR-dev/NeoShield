import { Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/toast.service';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe, TranslatePipe } from '../core/i18n.pipes';
import { badgeClass, title } from '../core/utils';

interface AdminUser {
  id: number;
  full_name: string;
  email: string;
  role_code: string;
  role_name: string;
  facility_id: number | null;
  nicu_id: number | null;
  is_active: number;
  last_login_at: string | null;
  facility_name: string | null;
  unit_name: string | null;
}

@Component({
  selector: 'app-admin',
  standalone: true,
  imports: [FormsModule, TranslatePipe, DateTextPipe],
  template: `
    <div class="page">
      <div class="page__head">
        <div>
          <h1>{{ 'Administration' | t }}</h1>
          <p class="page__sub">{{ 'Users, facilities, surveillance settings and the audit trail.' | t }}</p>
        </div>
      </div>

      <div class="tabs">
        @if (auth.has('users.manage')) {
          <button class="tab" [class.tab--active]="tab() === 'users'" (click)="openTab('users')">{{ 'Users' | t }}</button>
        }
        @if (auth.has('facilities.manage')) {
          <button class="tab" [class.tab--active]="tab() === 'facilities'" (click)="openTab('facilities')">{{ 'Facilities' | t }}</button>
        }
        @if (auth.has('settings.manage')) {
          <button class="tab" [class.tab--active]="tab() === 'settings'" (click)="openTab('settings')">{{ 'Settings' | t }}</button>
          <button class="tab" [class.tab--active]="tab() === 'platform'" (click)="openTab('platform')">{{ 'Platform' | t }}</button>
        }
        @if (auth.has('audit.read')) {
          <button class="tab" [class.tab--active]="tab() === 'audit'" (click)="openTab('audit')">{{ 'Audit log' | t }}</button>
        }
      </div>

      @if (tab() === 'users') {
        <section class="card">
          <div class="card__head">
            <h2>{{ 'User accounts' | t }}</h2>
            <button class="btn btn--sm" type="button" (click)="showUserForm.set(!showUserForm())">
              {{ (showUserForm() ? 'Close form' : 'Create user') | t }}
            </button>
          </div>

          @if (showUserForm()) {
            <form class="form-grid" (ngSubmit)="createUser()">
              <label class="field">{{ 'Full name' | t }}<input class="input" name="name" [(ngModel)]="newUser.full_name" required /></label>
              <label class="field">{{ 'Email' | t }}<input class="input" type="email" name="email" [(ngModel)]="newUser.email" required /></label>
              <label class="field">{{ 'Role' | t }}
                <select class="select" name="role" [(ngModel)]="newUser.role_code">
                  @for (role of roles(); track role.code) {
                    <option [value]="role.code">{{ role.name | t }}</option>
                  }
                </select>
              </label>
              <label class="field">{{ 'Facility' | t }}
                <select class="select" name="facility" [(ngModel)]="newUser.facility_id">
                  <option value="">{{ 'All facilities' | t }}</option>
                  @for (facility of facilities(); track facility.id) {
                    <option [value]="facility.id">{{ facility.name }}</option>
                  }
                </select>
              </label>
              <label class="field">{{ 'Unit' | t }}
                <select class="select" name="unit" [(ngModel)]="newUser.nicu_id">
                  <option value="">{{ 'No unit' | t }}</option>
                  @for (unit of units(); track unit.id) {
                    <option [value]="unit.id">{{ unit.name }}</option>
                  }
                </select>
              </label>
              <label class="field">{{ 'Temporary password' | t }}<input class="input" type="password" name="password" [(ngModel)]="newUser.password" /></label>
              <div class="form-actions">
                <button class="btn" type="submit">{{ 'Create user' | t }}</button>
              </div>
            </form>
          }

          <div class="table-wrap" style="margin-top:14px">
            <table class="table table--stack">
              <thead><tr><th>{{ 'Name' | t }}</th><th>{{ 'Email' | t }}</th><th>{{ 'Role' | t }}</th><th>{{ 'Scope' | t }}</th><th>{{ 'Last login' | t }}</th><th>{{ 'Status' | t }}</th><th>{{ 'Actions' | t }}</th></tr></thead>
              <tbody>
                @for (user of users(); track user.id) {
                  <tr>
                    <td [attr.data-label]="'Name' | t"><strong class="small">{{ user.full_name }}</strong></td>
                    <td class="small" [attr.data-label]="'Email' | t">{{ user.email }}</td>
                    <td [attr.data-label]="'Role' | t">
                      <select class="select" [(ngModel)]="user.role_code" (change)="updateUser(user)">
                        @for (role of roles(); track role.code) {
                          <option [value]="role.code">{{ role.name | t }}</option>
                        }
                      </select>
                    </td>
                    <td class="small" [attr.data-label]="'Scope' | t">{{ user.facility_name || ('All' | t) }}<br /><span class="muted">{{ user.unit_name || '' }}</span></td>
                    <td class="small" [attr.data-label]="'Last login' | t">{{ user.last_login_at ? (user.last_login_at | nsDate:'datetime') : ('Never' | t) }}</td>
                    <td [attr.data-label]="'Status' | t"><span [class]="user.is_active ? 'badge badge--good' : 'badge badge--muted'">{{ (user.is_active ? 'Active' : 'Inactive') | t }}</span></td>
                    <td [attr.data-label]="'Actions' | t">
                      <button class="btn btn--ghost btn--sm" type="button" (click)="toggleUser(user)">
                        {{ (user.is_active ? 'Deactivate' : 'Activate') | t }}
                      </button>
                    </td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        </section>
      }

      @if (tab() === 'facilities') {
        <div class="grid grid--2">
          <section class="card">
            <h2>{{ 'Facilities' | t }}</h2>
            <table class="table" style="margin-top:10px">
              <thead><tr><th>{{ 'Code' | t }}</th><th>{{ 'Name' | t }}</th><th>{{ 'City' | t }}</th><th>{{ 'Units' | t }}</th><th>{{ 'Patients' | t }}</th></tr></thead>
              <tbody>
                @for (facility of facilities(); track facility.id) {
                  <tr>
                    <td class="mono small">{{ facility.code }}</td>
                    <td class="small">{{ facility.name }}</td>
                    <td class="small">{{ facility.city }}</td>
                    <td>{{ facility.unit_count }}</td>
                    <td>{{ facility.patient_count }}</td>
                  </tr>
                }
              </tbody>
            </table>
            <div class="divider"></div>
            <h3>{{ 'Add a facility' | t }}</h3>
            <form class="form-grid" (ngSubmit)="createFacility()">
              <label class="field">{{ 'Code' | t }}<input class="input" name="fcode" [(ngModel)]="newFacility.code" /></label>
              <label class="field">{{ 'Name' | t }}<input class="input" name="fname" [(ngModel)]="newFacility.name" /></label>
              <label class="field">{{ 'City' | t }}<input class="input" name="fcity" [(ngModel)]="newFacility.city" /></label>
              <div class="form-actions"><button class="btn btn--sm" type="submit">{{ 'Add facility' | t }}</button></div>
            </form>
          </section>

          <section class="card">
            <h2>{{ 'NICU units' | t }}</h2>
            <table class="table" style="margin-top:10px">
              <thead><tr><th>{{ 'Unit' | t }}</th><th>{{ 'Facility' | t }}</th><th>{{ 'Beds' | t }}</th><th>{{ 'Active admissions' | t }}</th></tr></thead>
              <tbody>
                @for (unit of units(); track unit.id) {
                  <tr>
                    <td class="small">{{ unit.name }} <span class="mono muted">({{ unit.code }})</span></td>
                    <td class="small">{{ unit.facility_name }}</td>
                    <td>{{ unit.beds }}</td>
                    <td>{{ unit.active_admissions }}</td>
                  </tr>
                }
              </tbody>
            </table>
            <div class="divider"></div>
            <h3>{{ 'Add a NICU unit' | t }}</h3>
            <form class="form-grid" (ngSubmit)="createUnit()">
              <label class="field">{{ 'Facility' | t }}
                <select class="select" name="ufacility" [(ngModel)]="newUnit.facility_id">
                  <option value="">{{ 'Select facility' | t }}</option>
                  @for (facility of facilities(); track facility.id) {
                    <option [value]="facility.id">{{ facility.name }}</option>
                  }
                </select>
              </label>
              <label class="field">{{ 'Code' | t }}<input class="input" name="ucode" [(ngModel)]="newUnit.code" /></label>
              <label class="field">{{ 'Name' | t }}<input class="input" name="uname" [(ngModel)]="newUnit.name" /></label>
              <label class="field">{{ 'Beds' | t }}<input class="input" type="number" name="ubeds" [(ngModel)]="newUnit.beds" /></label>
              <div class="form-actions"><button class="btn btn--sm" type="submit">{{ 'Add unit' | t }}</button></div>
            </form>
          </section>
        </div>
      }

      @if (tab() === 'settings') {
        <div class="grid grid--2">
          <section class="card">
            <h2>{{ 'Surveillance and notification settings' | t }}</h2>
            <div class="stack" style="margin-top:12px">
              <label class="field">{{ 'Critical alert SLA (hours)' | t }}
                <input class="input" type="number" [(ngModel)]="settings['alert_sla_hours_critical']" />
              </label>
              <label class="field">{{ 'Standard alert SLA (hours)' | t }}
                <input class="input" type="number" [(ngModel)]="settings['alert_sla_hours_standard']" />
              </label>
              <label class="field">{{ 'Surveillance review window (days)' | t }}
                <input class="input" type="number" [(ngModel)]="settings['surveillance_review_days']" />
              </label>
              <label class="field">{{ 'Email notifications' | t }}
                <select class="select" [(ngModel)]="settings['notification_email_enabled']">
                  <option value="0">{{ 'Disabled' | t }}</option>
                  <option value="1">{{ 'Enabled (needs mail server configuration)' | t }}</option>
                </select>
              </label>
              <button class="btn" type="button" (click)="saveSettings()">{{ 'Save settings' | t }}</button>
            </div>
          </section>
          <section class="card">
            <h2>{{ 'Environment' | t }}</h2>
            <dl class="kv" style="margin-top:10px">
              <dt>{{ 'Application' | t }}</dt><dd>NeoShield · {{ environment['app_env'] }}</dd>
              <dt>{{ 'Database' | t }}</dt><dd>{{ environment['database'] }}</dd>
              <dt>{{ 'AI service' | t }}</dt><dd>{{ environment['ai_url'] }}</dd>
              <dt>{{ 'Session lifetime' | t }}</dt><dd>{{ hoursText() }}</dd>
            </dl>
            <p class="note" style="margin-top:12px">
              {{ 'Email delivery and single sign-on are not configured in this demonstration environment. Alerts appear in-app and in the notification centre.' | t }}
            </p>
          </section>
        </div>
      }

      @if (tab() === 'platform') {
        <div class="grid grid--kpi">
          @for (item of platformCounts(); track item.label) {
            <article class="card">
              <p class="small muted" style="margin:0 0 6px; text-transform:uppercase; letter-spacing:.05em">{{ item.label | t }}</p>
              <p style="font-size:24px; font-weight:700; margin:0; color:var(--navy)">{{ item.value }}</p>
            </article>
          }
        </div>
        <div class="grid grid--2">
          <section class="card">
            <h2>{{ 'Users by role' | t }}</h2>
            <table class="table" style="margin-top:10px">
              <thead><tr><th>{{ 'Role' | t }}</th><th>{{ 'Users' | t }}</th></tr></thead>
              <tbody>
                @for (role of platformRoles(); track role.code) {
                  <tr><td class="small">{{ role.name | t }}</td><td>{{ role.users }}</td></tr>
                }
              </tbody>
            </table>
          </section>
          <section class="card">
            <h2>{{ 'Recent sign-in attempts' | t }}</h2>
            <table class="table" style="margin-top:10px">
              <thead><tr><th>{{ 'When' | t }}</th><th>{{ 'Email' | t }}</th><th>{{ 'Result' | t }}</th><th>{{ 'IP' | t }}</th></tr></thead>
              <tbody>
                @for (login of platformLogins(); track login.created_at + login.email) {
                  <tr>
                    <td class="small">{{ login.created_at | nsDate:'datetime' }}</td>
                    <td class="small">{{ login.email }}</td>
                    <td><span [class]="login.success ? 'badge badge--good' : 'badge badge--alert'">{{ (login.success ? 'Success' : 'Failed') | t }}</span></td>
                    <td class="mono small">{{ login.ip }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </section>
        </div>
      }

      @if (tab() === 'audit') {
        <section class="card">
          <div class="card__head">
            <h2>{{ 'Audit log' | t }}</h2>
            <span class="small muted">{{ 'Latest 200 events' | t }}</span>
          </div>
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>{{ 'When' | t }}</th><th>{{ 'User' | t }}</th><th>{{ 'Action' | t }}</th><th>{{ 'Entity' | t }}</th><th>{{ 'Details' | t }}</th><th>{{ 'IP' | t }}</th></tr></thead>
              <tbody>
                @for (entry of audit(); track entry.id) {
                  <tr>
                    <td class="small">{{ entry.created_at | nsDate:'datetime' }}</td>
                    <td class="small">{{ entry.full_name || ('System' | t) }}</td>
                    <td class="mono small">{{ entry.action }}</td>
                    <td class="small">{{ entry.entity }}{{ entry.entity_id ? ' #' + entry.entity_id : '' }}</td>
                    <td class="mono small" style="max-width:320px; overflow:hidden; text-overflow:ellipsis">{{ entry.details }}</td>
                    <td class="mono small">{{ entry.ip }}</td>
                  </tr>
                }
                @empty {
                  <tr><td colspan="6" class="table__empty">{{ 'No audit entries.' | t }}</td></tr>
                }
              </tbody>
            </table>
          </div>
        </section>
      }
    </div>
  `,
  styles: [
    `
      .form-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
        gap: 10px;
        margin-top: 10px;
      }
      .stack {
        display: flex;
        flex-direction: column;
        gap: 10px;
      }
      .form-actions {
        display: flex;
        align-items: flex-end;
      }
      table .select {
        min-width: 220px;
      }
    `,
  ],
})
export class AdminComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  private i18n = inject(I18nService);
  readonly auth = inject(AuthService);

  readonly tab = signal<'users' | 'facilities' | 'settings' | 'platform' | 'audit'>('users');
  readonly users = signal<AdminUser[]>([]);
  readonly roles = signal<{ code: string; name: string }[]>([]);
  readonly facilities = signal<{ id: number; code: string; name: string; city: string; unit_count: number; patient_count: number }[]>([]);
  readonly units = signal<{ id: number; name: string; code: string; facility_id: number; facility_name: string; beds: number; active_admissions: number }[]>([]);
  readonly audit = signal<any[]>([]);
  readonly showUserForm = signal(false);
  readonly platformCounts = signal<{ label: string; value: number }[]>([]);
  readonly platformRoles = signal<{ code: string; name: string; users: number }[]>([]);
  readonly platformLogins = signal<{ email: string; success: number; ip: string; created_at: string }[]>([]);

  settings: Record<string, string> = {};
  environment: Record<string, string> = {};

  newUser = { full_name: '', email: '', role_code: 'nurse', facility_id: '', nicu_id: '', password: '' };
  newFacility = { code: '', name: '', city: '' };
  newUnit = { facility_id: '', code: '', name: '', beds: 8 };

  readonly badge = badgeClass;
  readonly label = title;

  hoursText(): string {
    return this.i18n.fill('{n} hours', { n: this.environment['token_ttl_hours'] ?? '' });
  }

  ngOnInit(): void {
    if (this.auth.has('users.manage')) {
      this.loadUsers();
      this.loadFacilities();
    } else if (this.auth.has('facilities.manage')) {
      this.tab.set('facilities');
      this.loadFacilities();
    } else if (this.auth.has('settings.manage')) {
      this.tab.set('settings');
    }
    this.loadSettings();
    this.loadAudit();
    this.loadPlatform();
  }

  openTab(name: 'users' | 'facilities' | 'settings' | 'platform' | 'audit'): void {
    this.tab.set(name);
  }

  createUser(): void {
    if (!this.newUser.full_name || !this.newUser.email || !this.newUser.password) {
      this.toast.error(this.i18n.t('Name, email and password are required.'));
      return;
    }
    this.api.post('/admin/users', {
      ...this.newUser,
      facility_id: this.newUser.facility_id ? Number(this.newUser.facility_id) : null,
      nicu_id: this.newUser.nicu_id ? Number(this.newUser.nicu_id) : null,
    }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t('User created.'));
        this.newUser = { full_name: '', email: '', role_code: 'nurse', facility_id: '', nicu_id: '', password: '' };
        this.showUserForm.set(false);
        this.loadUsers();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  updateUser(user: AdminUser): void {
    this.api.put(`/admin/users/${user.id}`, { role_code: user.role_code, is_active: !!user.is_active }).subscribe({
      next: () => this.toast.success(this.i18n.t('User updated.')),
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  toggleUser(user: AdminUser): void {
    if (user.is_active && !confirm(this.i18n.fill('Deactivate {name}? All sessions end immediately.', { name: user.full_name }))) {
      return;
    }
    this.api.put(`/admin/users/${user.id}`, { is_active: !user.is_active }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t(user.is_active ? 'User deactivated.' : 'User activated.'));
        this.loadUsers();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  createFacility(): void {
    this.api.post('/admin/facilities', this.newFacility).subscribe({
      next: () => {
        this.toast.success(this.i18n.t('Facility created.'));
        this.newFacility = { code: '', name: '', city: '' };
        this.loadFacilities();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  createUnit(): void {
    if (!this.newUnit.facility_id) {
      this.toast.error(this.i18n.t('Select a facility.'));
      return;
    }
    this.api.post('/admin/units', { ...this.newUnit, facility_id: Number(this.newUnit.facility_id) }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t('NICU unit created.'));
        this.newUnit = { facility_id: '', code: '', name: '', beds: 8 };
        this.loadFacilities();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  saveSettings(): void {
    this.api.put('/admin/settings', { settings: this.settings }).subscribe({
      next: () => this.toast.success(this.i18n.t('Settings saved.')),
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  private loadUsers(): void {
    this.api.get<{ data: AdminUser[]; roles: { code: string; name: string }[] }>('/admin/users').subscribe({
      next: (response) => {
        this.users.set(response.data);
        this.roles.set(response.roles);
      },
      error: () => undefined,
    });
  }

  private loadFacilities(): void {
    this.api.get<{ data: any[]; units: any[] }>('/admin/facilities').subscribe({
      next: (response) => {
        this.facilities.set(response.data);
        this.units.set(response.units);
      },
      error: () => undefined,
    });
  }

  private loadSettings(): void {
    this.api.get<{ data: Record<string, string>; environment: Record<string, string> }>('/admin/settings').subscribe({
      next: (response) => {
        this.settings = { ...response.data };
        this.environment = response.environment;
      },
      error: () => undefined,
    });
  }

  private loadAudit(): void {
    this.api.get<{ data: any[] }>('/admin/audit-logs').subscribe({
      next: (response) => this.audit.set(response.data),
      error: () => undefined,
    });
  }

  private loadPlatform(): void {
    this.api.get<{ counts: Record<string, number>; roles: any[]; logins: any[] }>('/admin/platform').subscribe({
      next: (response) => {
        this.platformCounts.set(
          Object.entries(response.counts).map(([label, value]) => ({
            label: title(label),
            value: Number(value),
          })),
        );
        this.platformRoles.set(response.roles);
        this.platformLogins.set(response.logins);
      },
      error: () => undefined,
    });
  }
}
