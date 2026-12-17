import { Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { ApiService } from '../core/api.service';
import { ToastService } from '../core/toast.service';
import { Pagination } from '../core/models';
import { I18nService } from '../core/i18n.service';
import { TranslatePipe } from '../core/i18n.pipes';
import { badgeClass, title, today, daysAgo } from '../core/utils';

interface AlertRow {
  id: number;
  alert_code: string;
  category: string;
  source: string;
  severity: string;
  priority: number;
  status: string;
  explanation: string;
  created_at: string;
  sla_due_at: string;
  patient_code: string | null;
  unit_name: string;
  admission_id: number | null;
  assigned_to_name: string | null;
  age_hours: number;
}

@Component({
  selector: 'app-alerts',
  standalone: true,
  imports: [FormsModule, RouterLink, TranslatePipe],
  template: `
    <div class="page">
      <div class="page__head">
        <div>
          <h1>{{ 'Alert queue' | t }}</h1>
          <p class="page__sub">
            {{ 'Signals that need review. Verification, dismissal and investigation are documented with the reviewer and the reason.' | t }}
          </p>
        </div>
        <span class="badge badge--info">{{ filterCount() }}</span>
      </div>

      <section class="card">
        <div class="toolbar">
          <label class="field" style="min-width:220px">
            {{ 'Search' | t }}
            <input class="input" type="search" [(ngModel)]="search" (keyup.enter)="load(1)" [placeholder]="'Alert code, patient or explanation' | t" />
          </label>
          <label class="field">
            {{ 'Status' | t }}
            <select class="select" [(ngModel)]="status" (change)="load(1)">
              <option value="pending">{{ 'Awaiting review' | t }}</option>
              <option value="">{{ 'All statuses' | t }}</option>
              <option value="new">{{ 'New' | t }}</option>
              <option value="assigned">{{ 'Assigned' | t }}</option>
              <option value="under_review">{{ 'Under review' | t }}</option>
              <option value="verified">{{ 'Verified' | t }}</option>
              <option value="dismissed">{{ 'Dismissed' | t }}</option>
              <option value="investigation">{{ 'Investigation opened' | t }}</option>
              <option value="resolved">{{ 'Resolved' | t }}</option>
            </select>
          </label>
          <label class="field">
            {{ 'Category' | t }}
            <select class="select" [(ngModel)]="category" (change)="load(1)">
              <option value="">{{ 'All categories' | t }}</option>
              <option value="laboratory">{{ 'Laboratory' | t }}</option>
              <option value="clinical">{{ 'Clinical' | t }}</option>
              <option value="device">{{ 'Device' | t }}</option>
              <option value="data_quality">{{ 'Data quality' | t }}</option>
              <option value="incident">{{ 'Incident' | t }}</option>
              <option value="aggregate">{{ 'Aggregate trend' | t }}</option>
              <option value="ai_anomaly">{{ 'AI anomaly' | t }}</option>
              <option value="corrective_action">{{ 'Corrective action' | t }}</option>
            </select>
          </label>
          <label class="field">
            {{ 'Priority' | t }}
            <select class="select" [(ngModel)]="priority" (change)="load(1)">
              <option value="">{{ 'Any priority' | t }}</option>
              <option value="1">{{ '1 · High' | t }}</option>
              <option value="2">{{ '2 · Medium' | t }}</option>
              <option value="3">{{ '3 · Routine' | t }}</option>
            </select>
          </label>
          <label class="field">{{ 'From' | t }}<input class="input" type="date" [(ngModel)]="from" (change)="load(1)" /></label>
          <label class="field">{{ 'To' | t }}<input class="input" type="date" [(ngModel)]="to" (change)="load(1)" /></label>
          <button class="btn btn--ghost" type="button" (click)="load(1)">{{ 'Apply' | t }}</button>
          @if (loading()) {
            <span class="loading"><span class="spinner"></span>{{ 'Loading…' | t }}</span>
          }
        </div>

        <div class="table-wrap" style="margin-top:14px">
          <table class="table table--clickable">
            <thead>
              <tr><th>{{ 'Priority' | t }}</th><th>{{ 'Alert' | t }}</th><th>{{ 'Category' | t }}</th><th>{{ 'Patient / unit' | t }}</th><th>{{ 'Age' | t }}</th><th>{{ 'Assignee' | t }}</th><th>{{ 'Status' | t }}</th></tr>
            </thead>
            <tbody>
              @for (alert of rows(); track alert.id) {
                <tr [routerLink]="['/alerts', alert.id]">
                  <td>
                    <span [class]="alert.priority === 1 ? 'badge badge--alert' : (alert.priority === 2 ? 'badge badge--warn' : 'badge badge--muted')">
                      P{{ alert.priority }}
                    </span>
                  </td>
                  <td>
                    <strong class="small mono">{{ alert.alert_code }}</strong>
                    <p class="small muted" style="margin:3px 0 0; max-width:420px">{{ alert.explanation }}</p>
                  </td>
                  <td>{{ label(alert.category) | t }}</td>
                  <td class="small">{{ alert.patient_code || ('Unit level' | t) }}<br /><span class="muted">{{ alert.unit_name }}</span></td>
                  <td class="small">{{ alert.age_hours }} {{ 'h' | t }}</td>
                  <td class="small">{{ alert.assigned_to_name || ('Unassigned' | t) }}</td>
                  <td><span [class]="badge(alert.status)">{{ label(alert.status) | t }}</span></td>
                </tr>
              } @empty {
                <tr><td colspan="7" class="table__empty">{{ 'No alerts match these filters.' | t }}</td></tr>
              }
            </tbody>
          </table>
        </div>

        <div class="pager">
          <span class="muted small">{{ countText() }}</span>
          <div class="btn-row">
            <button class="btn btn--ghost btn--sm" type="button" [disabled]="meta().page <= 1" (click)="load(meta().page - 1)">{{ 'Previous' | t }}</button>
            <span class="small muted">{{ pageText() }}</span>
            <button class="btn btn--ghost btn--sm" type="button" [disabled]="meta().page >= meta().pages" (click)="load(meta().page + 1)">{{ 'Next' | t }}</button>
          </div>
        </div>
      </section>
    </div>
  `,
  styles: [
    `
      .pager {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-top: 14px;
        flex-wrap: wrap;
        gap: 10px;
      }
      tr[routerLink] {
        cursor: pointer;
      }
    `,
  ],
})
export class AlertsComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  private i18n = inject(I18nService);

  readonly rows = signal<AlertRow[]>([]);
  readonly meta = signal<Pagination>({ page: 1, per_page: 20, total: 0, pages: 0 });
  readonly loading = signal(false);

  search = '';
  status = 'pending';
  category = '';
  priority = '';
  from = daysAgo(180);
  to = today();

  readonly badge = badgeClass;
  readonly label = title;

  filterCount(): string {
    return this.i18n.fill('{n} alert(s) in filter', { n: this.meta().total });
  }

  countText(): string {
    return this.i18n.fill('{n} alert(s)', { n: this.meta().total });
  }

  pageText(): string {
    return this.i18n.fill('Page {page} of {pages}', { page: this.meta().page, pages: this.meta().pages || 1 });
  }

  ngOnInit(): void {
    this.load(1);
  }

  load(page: number): void {
    this.loading.set(true);
    this.api
      .get<{ data: AlertRow[]; meta: Pagination }>('/alerts', {
        search: this.search,
        status: this.status,
        category: this.category,
        priority: this.priority,
        from: this.from,
        to: this.to,
        page,
        per_page: 20,
      })
      .subscribe({
        next: (response) => {
          this.rows.set(response.data);
          this.meta.set(response.meta);
          this.loading.set(false);
        },
        error: (error: unknown) => {
          this.loading.set(false);
          this.toast.error(this.api.errorMessage(error));
        },
      });
  }
}
