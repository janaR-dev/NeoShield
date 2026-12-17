import { Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/toast.service';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe, TranslatePipe } from '../core/i18n.pipes';

@Component({
  selector: 'app-settings',
  standalone: true,
  imports: [FormsModule, TranslatePipe, DateTextPipe],
  template: `
    <div class="page">
      <div class="page__head">
        <div>
          <h1>{{ 'My account' | t }}</h1>
          <p class="page__sub">{{ 'Your role, scope and sign-in history.' | t }}</p>
        </div>
      </div>

      <div class="grid grid--2">
        <section class="card">
          <h2>{{ 'Profile' | t }}</h2>
          <dl class="kv" style="margin-top:12px">
            <dt>{{ 'Name' | t }}</dt><dd>{{ user()?.full_name }}</dd>
            <dt>{{ 'Email' | t }}</dt><dd>{{ user()?.email }}</dd>
            <dt>{{ 'Role' | t }}</dt><dd>{{ user()?.role_name }}</dd>
            <dt>{{ 'Facility' | t }}</dt><dd>{{ user()?.facility_name || ('All facilities' | t) }}</dd>
            <dt>{{ 'Unit' | t }}</dt><dd>{{ user()?.nicu_name || ('All units in scope' | t) }}</dd>
            <dt>{{ 'Permissions' | t }}</dt>
            <dd class="pill-row">
              @for (permission of permissions(); track permission) {
                <span class="badge">{{ permission }}</span>
              }
            </dd>
          </dl>
        </section>

        <section class="card">
          <h2>{{ 'Change password' | t }}</h2>
          <div class="stack" style="margin-top:12px">
            <label class="field">{{ 'Current password' | t }}<input class="input" type="password" [(ngModel)]="current" /></label>
            <label class="field">{{ 'New password (8+ characters)' | t }}<input class="input" type="password" [(ngModel)]="next" /></label>
            <label class="field">{{ 'Repeat new password' | t }}<input class="input" type="password" [(ngModel)]="repeat" /></label>
            <button class="btn" type="button" (click)="changePassword()">{{ 'Change password' | t }}</button>
            <p class="note">{{ 'A password change signs out your other sessions.' | t }}</p>
          </div>
        </section>
      </div>

      <section class="card">
        <h2>{{ 'Recent sign-in activity' | t }}</h2>
        <div class="table-wrap" style="margin-top:10px">
          <table class="table table--stack">
            <thead><tr><th>{{ 'When' | t }}</th><th>{{ 'Result' | t }}</th><th>{{ 'IP' | t }}</th><th>{{ 'Device' | t }}</th></tr></thead>
            <tbody>
              @for (entry of history(); track entry.created_at + entry.ip) {
                <tr>
                  <td class="small" [attr.data-label]="'When' | t">{{ entry.created_at | nsDate:'datetime' }}</td>
                  <td [attr.data-label]="'Result' | t"><span [class]="entry.success ? 'badge badge--good' : 'badge badge--alert'">{{ (entry.success ? 'Success' : 'Failed') | t }}</span></td>
                  <td class="mono small" [attr.data-label]="'IP' | t">{{ entry.ip }}</td>
                  <td class="small muted" [attr.data-label]="'Device' | t">{{ entry.user_agent }}</td>
                </tr>
              }
              @empty {
                <tr><td colspan="4" class="table__empty">{{ 'No sign-in history.' | t }}</td></tr>
              }
            </tbody>
          </table>
        </div>
      </section>
    </div>
  `,
  styles: [
    `
      .stack {
        display: flex;
        flex-direction: column;
        gap: 10px;
      }
    `,
  ],
})
export class SettingsComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  private i18n = inject(I18nService);
  readonly auth = inject(AuthService);

  readonly user = this.auth.user;
  readonly permissions = this.auth.permissions;
  readonly history = signal<{ created_at: string; success: number; ip: string; user_agent: string }[]>([]);

  current = '';
  next = '';
  repeat = '';

  ngOnInit(): void {
    this.api.get<{ history: { created_at: string; success: number; ip: string; user_agent: string }[] }>('/auth/login-history').subscribe({
      next: (response) => this.history.set(response.history),
      error: () => undefined,
    });
  }

  changePassword(): void {
    if (this.next.length < 8) {
      this.toast.error(this.i18n.t('The new password must have at least 8 characters.'));
      return;
    }
    if (this.next !== this.repeat) {
      this.toast.error(this.i18n.t('The new passwords do not match.'));
      return;
    }
    this.api.post('/auth/change-password', { current_password: this.current, new_password: this.next }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t('Password changed.'));
        this.current = '';
        this.next = '';
        this.repeat = '';
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }
}
