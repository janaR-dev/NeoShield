import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/toast.service';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe, TranslatePipe } from '../core/i18n.pipes';
import { Unit } from '../core/models';
import { KpiCardComponent } from '../shared/kpi-card.component';
import { badgeClass, title, today } from '../core/utils';

interface PreventionSummary {
  range: { from: string; to: string };
  kpis: {
    hand_hygiene_compliance_pct: number | null;
    hand_hygiene_observed: number;
    bundle_compliance_pct: number | null;
    bundle_checks: number;
    central_line_days: number;
    clabsi_verified: number;
    clabsi_rate_per_1000_line_days: number | null;
    mdro_isolates: number;
    exposure_without_isolation: number;
    cleaning_pass_pct: number | null;
    antimicrobial_days_per_1000_patient_days: number | null;
    vae_signals: number;
  };
  units: any[];
  hand_hygiene: any[];
  bundles: any[];
  exposures: any[];
  cleaning: any[];
  antimicrobials: any[];
  lines: any[];
  methodology: string[];
}

type Tab = 'hand_hygiene' | 'bundles' | 'lines' | 'cleaning' | 'exposures' | 'antimicrobials';

interface AdmissionOption {
  id: number;
  admission_code: string;
  patient_code: string;
  nicu_id: number;
}

@Component({
  selector: 'app-prevention',
  standalone: true,
  imports: [FormsModule, TranslatePipe, DateTextPipe, KpiCardComponent],
  template: `
    <div class="page">
      <div class="page__head">
        <div>
          <h1>{{ 'Infection prevention' | t }}</h1>
          <p class="page__sub">
            {{ 'Prevention work in one place: hand hygiene audits, care bundles, line reviews, cleaning, exposures and antimicrobial use. These records also feed the surveillance rules.' | t }}
          </p>
        </div>
        <div class="btn-row">
          <span class="small muted">{{ periodText() }}</span>
        </div>
      </div>

      @if (summary(); as data) {
        <div class="kpis">
          <app-kpi-card [label]="'Hand hygiene' | t"
            [value]="data.kpis.hand_hygiene_compliance_pct !== null ? data.kpis.hand_hygiene_compliance_pct + '%' : '—'"
            [hint]="observedText(data.kpis.hand_hygiene_observed)"
            [tone]="complianceTone(data.kpis.hand_hygiene_compliance_pct)" />
          <app-kpi-card [label]="'Bundle compliance' | t"
            [value]="data.kpis.bundle_compliance_pct !== null ? data.kpis.bundle_compliance_pct + '%' : '—'"
            [hint]="checksText(data.kpis.bundle_checks)"
            [tone]="complianceTone(data.kpis.bundle_compliance_pct)" />
          <app-kpi-card [label]="'Line infection rate' | t"
            [value]="data.kpis.clabsi_rate_per_1000_line_days ?? '—'"
            [hint]="lineDaysText(data.kpis.central_line_days)" />
          <app-kpi-card [label]="'Verified line infections' | t"
            [value]="data.kpis.clabsi_verified"
            [hint]="'After IPC review' | t" />
          <app-kpi-card [label]="'Resistant isolates' | t"
            [value]="data.kpis.mdro_isolates"
            [hint]="'Cohorting list' | t"
            [tone]="data.kpis.mdro_isolates > 0 ? 'warn' : 'teal'" />
          <app-kpi-card [label]="'Exposures without isolation' | t"
            [value]="data.kpis.exposure_without_isolation"
            [hint]="'Open exposure actions' | t"
            [tone]="data.kpis.exposure_without_isolation > 0 ? 'critical' : 'teal'" />
          <app-kpi-card [label]="'Cleaning pass rate' | t"
            [value]="data.kpis.cleaning_pass_pct !== null ? data.kpis.cleaning_pass_pct + '%' : '—'"
            [hint]="'Environmental audits' | t"
            [tone]="complianceTone(data.kpis.cleaning_pass_pct)" />
          <app-kpi-card [label]="'Antimicrobial days' | t"
            [value]="data.kpis.antimicrobial_days_per_1000_patient_days ?? '—'"
            [hint]="'Per 1000 patient-days' | t" />
        </div>

        <section class="card" style="margin-top:16px">
          <div class="card__head">
            <div>
              <h2>{{ 'Prevention by unit' | t }}</h2>
              <p class="card__hint">{{ 'Rates use the denominator that belongs to them. A dash means the denominator is missing.' | t }}</p>
            </div>
            <span class="small muted">{{ data.kpis.vae_signals }} {{ 'ventilator signals' | t }}</span>
          </div>
          <div class="table-wrap">
            <table class="table table--stack">
              <thead>
                <tr>
                  <th>{{ 'Unit' | t }}</th>
                  <th>{{ 'Line days' | t }}</th>
                  <th>{{ 'Line infection rate' | t }}</th>
                  <th>{{ 'Hand hygiene' | t }}</th>
                  <th>{{ 'Bundles' | t }}</th>
                  <th>{{ 'Cleaning' | t }}</th>
                  <th>{{ 'Antimicrobial days' | t }}</th>
                  <th>{{ 'Resistant isolates' | t }}</th>
                </tr>
              </thead>
              <tbody>
                @for (unit of data.units; track unit.unit_code) {
                  <tr>
                    <td [attr.data-label]="'Unit' | t">{{ unit.unit }}</td>
                    <td [attr.data-label]="'Line days' | t">{{ unit.central_line_days }}</td>
                    <td [attr.data-label]="'Line infection rate' | t">
                      {{ unit.clabsi_rate_per_1000_line_days ?? '—' }}
                      <span class="small muted">({{ unit.clabsi_verified }}/{{ unit.clabsi_events }})</span>
                    </td>
                    <td [attr.data-label]="'Hand hygiene' | t">{{ unit.hand_hygiene_compliance_pct !== null ? unit.hand_hygiene_compliance_pct + '%' : '—' }}</td>
                    <td [attr.data-label]="'Bundles' | t">{{ unit.bundle_compliance_pct !== null ? unit.bundle_compliance_pct + '%' : '—' }}</td>
                    <td [attr.data-label]="'Cleaning' | t">{{ unit.cleaning_pass_pct !== null ? unit.cleaning_pass_pct + '%' : '—' }}</td>
                    <td [attr.data-label]="'Antimicrobial days' | t">{{ unit.antimicrobial_days_per_1000_patient_days ?? '—' }}</td>
                    <td [attr.data-label]="'Resistant isolates' | t">{{ unit.mdro_isolates }}</td>
                  </tr>
                }
                @empty {
                  <tr><td colspan="8" class="table__empty">{{ 'No unit data in this period.' | t }}</td></tr>
                }
              </tbody>
            </table>
          </div>

          <div class="divider"></div>
          <h3>{{ 'Line infection by birth weight' | t }}</h3>
          <p class="card__hint">{{ 'Line-days and verified signals per band. Small infants carry the highest risk.' | t }}</p>
          <div class="table-wrap">
            <table class="table table--stack">
              <thead>
                <tr><th>{{ 'Unit' | t }}</th><th>{{ 'Birth weight band' | t }}</th><th>{{ 'Verified' | t }}</th><th>{{ 'Line days' | t }}</th><th>{{ 'Rate' | t }}</th></tr>
              </thead>
              <tbody>
                @for (row of bands(data.units); track row.key) {
                  <tr>
                    <td [attr.data-label]="'Unit' | t">{{ row.unit }}</td>
                    <td [attr.data-label]="'Birth weight band' | t">{{ bandLabel(row.band) | t }}</td>
                    <td [attr.data-label]="'Verified' | t">{{ row.events }}</td>
                    <td [attr.data-label]="'Line days' | t">{{ row.line_days }}</td>
                    <td [attr.data-label]="'Rate' | t">{{ row.rate ?? '—' }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        </section>

        <div class="tabs" style="margin-top:18px">
          <button class="tab" [class.tab--active]="tab() === 'hand_hygiene'" (click)="tab.set('hand_hygiene')">{{ 'Hand hygiene' | t }}</button>
          <button class="tab" [class.tab--active]="tab() === 'bundles'" (click)="tab.set('bundles')">{{ 'Care bundles' | t }}</button>
          <button class="tab" [class.tab--active]="tab() === 'lines'" (click)="tab.set('lines')">{{ 'Lines and ventilation' | t }}</button>
          <button class="tab" [class.tab--active]="tab() === 'cleaning'" (click)="tab.set('cleaning')">{{ 'Environment' | t }}</button>
          <button class="tab" [class.tab--active]="tab() === 'exposures'" (click)="tab.set('exposures')">{{ 'Exposures' | t }}</button>
          <button class="tab" [class.tab--active]="tab() === 'antimicrobials'" (click)="tab.set('antimicrobials')">{{ 'Antimicrobials' | t }}</button>
        </div>

        @if (tab() === 'hand_hygiene') {
          <div class="grid grid--sidebar">
            <section class="card">
              <h2>{{ 'Hand hygiene audits' | t }}</h2>
              <div class="table-wrap">
                <table class="table table--stack">
                  <thead><tr><th>{{ 'Date' | t }}</th><th>{{ 'Unit' | t }}</th><th>{{ 'Shift' | t }}</th><th>{{ 'Role' | t }}</th><th>{{ 'Observed' | t }}</th><th>{{ 'Compliance' | t }}</th></tr></thead>
                  <tbody>
                    @for (row of data.hand_hygiene; track row.id) {
                      <tr>
                        <td [attr.data-label]="'Date' | t">{{ row.audit_date | nsDate }}</td>
                        <td [attr.data-label]="'Unit' | t">{{ row.unit_name }}</td>
                        <td [attr.data-label]="'Shift' | t">{{ label(row.shift) | t }}</td>
                        <td [attr.data-label]="'Role' | t">{{ label(row.staff_role) | t }}</td>
                        <td [attr.data-label]="'Observed' | t">{{ row.moments_compliant }}/{{ row.moments_observed }}</td>
                        <td [attr.data-label]="'Compliance' | t">{{ pct(row.moments_compliant, row.moments_observed) }}%</td>
                      </tr>
                    }
                    @empty {
                      <tr><td colspan="6" class="table__empty">{{ 'No hand hygiene audits in this period.' | t }}</td></tr>
                    }
                  </tbody>
                </table>
              </div>
            </section>
            @if (auth.has('prevention.write')) {
              <section class="card">
                <h2>{{ 'Record an audit' | t }}</h2>
                <form class="stack" (ngSubmit)="saveHandHygiene()">
                  <label class="field">{{ 'NICU unit' | t }}
                    <select class="select" name="hhUnit" [(ngModel)]="hh.nicu_id" required>
                      <option value="">{{ 'Select unit' | t }}</option>
                      @for (unit of units(); track unit.id) { <option [value]="unit.id">{{ unit.name }}</option> }
                    </select>
                  </label>
                  <label class="field">{{ 'Date' | t }}<input class="input" type="date" name="hhDate" [(ngModel)]="hh.audit_date" /></label>
                  <label class="field">{{ 'Shift' | t }}
                    <select class="select" name="hhShift" [(ngModel)]="hh.shift">
                      <option value="day">{{ 'Day' | t }}</option><option value="evening">{{ 'Evening' | t }}</option><option value="night">{{ 'Night' | t }}</option>
                    </select>
                  </label>
                  <label class="field">{{ 'Staff role' | t }}
                    <select class="select" name="hhRole" [(ngModel)]="hh.staff_role">
                      <option value="nurse">{{ 'Nurse' | t }}</option><option value="doctor">{{ 'Doctor' | t }}</option>
                      <option value="midwife">{{ 'Midwife' | t }}</option><option value="support_worker">{{ 'Support worker' | t }}</option>
                    </select>
                  </label>
                  <label class="field">{{ 'Moments observed' | t }}<input class="input" type="number" min="1" name="hhObserved" [(ngModel)]="hh.moments_observed" /></label>
                  <label class="field">{{ 'Compliant moments' | t }}<input class="input" type="number" min="0" name="hhCompliant" [(ngModel)]="hh.moments_compliant" /></label>
                  <label class="field">{{ 'Notes' | t }}<textarea class="textarea" name="hhNotes" [(ngModel)]="hh.notes"></textarea></label>
                  <button class="btn" type="submit" [disabled]="saving()">{{ 'Save audit' | t }}</button>
                </form>
              </section>
            }
          </div>
        }

        @if (tab() === 'bundles') {
          <div class="grid grid--sidebar">
            <section class="card">
              <h2>{{ 'Bundle checks' | t }}</h2>
              <div class="table-wrap">
                <table class="table table--stack">
                  <thead><tr><th>{{ 'Date' | t }}</th><th>{{ 'Patient' | t }}</th><th>{{ 'Bundle' | t }}</th><th>{{ 'Items' | t }}</th><th>{{ 'Result' | t }}</th></tr></thead>
                  <tbody>
                    @for (row of data.bundles; track row.id) {
                      <tr>
                        <td [attr.data-label]="'Date' | t">{{ row.checked_on | nsDate }}</td>
                        <td class="mono" [attr.data-label]="'Patient' | t">{{ row.patient_code || '—' }}</td>
                        <td [attr.data-label]="'Bundle' | t">{{ label(row.bundle_type) | t }}</td>
                        <td [attr.data-label]="'Items' | t">{{ row.items_passed }}/{{ row.items_total }}</td>
                        <td [attr.data-label]="'Result' | t">
                          <span [class]="row.passed ? 'badge badge--good' : 'badge badge--alert'">{{ (row.passed ? 'Passed' : 'Failed') | t }}</span>
                        </td>
                      </tr>
                    }
                    @empty {
                      <tr><td colspan="5" class="table__empty">{{ 'No bundle checks in this period.' | t }}</td></tr>
                    }
                  </tbody>
                </table>
              </div>
            </section>
            @if (auth.has('prevention.write')) {
              <section class="card">
                <h2>{{ 'Record a bundle check' | t }}</h2>
                <form class="stack" (ngSubmit)="saveBundle()">
                  <label class="field">{{ 'Admission' | t }}
                    <select class="select" name="bAdmission" [(ngModel)]="bundle.admission_id" required>
                      <option value="">{{ 'Select admission' | t }}</option>
                      @for (admission of admissions(); track admission.id) { <option [value]="admission.id">{{ admission.patient_code }}</option> }
                    </select>
                  </label>
                  <label class="field">{{ 'Bundle' | t }}
                    <select class="select" name="bType" [(ngModel)]="bundle.bundle_type">
                      <option value="central_line_maintenance">{{ 'Central line maintenance' | t }}</option>
                      <option value="central_line_insertion">{{ 'Central line insertion' | t }}</option>
                      <option value="ventilator">{{ 'Ventilator care' | t }}</option>
                    </select>
                  </label>
                  <label class="field">{{ 'Date' | t }}<input class="input" type="date" name="bDate" [(ngModel)]="bundle.checked_on" /></label>
                  <div class="checklist">
                    @for (item of checklistItems; track item) {
                      <label class="checklist__item">
                        <input type="checkbox" [checked]="checklist[item]" (change)="toggleItem(item, $any($event.target).checked)" />
                        {{ label(item) | t }}
                      </label>
                    }
                  </div>
                  <button class="btn" type="submit" [disabled]="saving()">{{ 'Save check' | t }}</button>
                </form>
              </section>
            }
          </div>
        }

        @if (tab() === 'lines') {
          <section class="card">
            <h2>{{ 'Active lines and ventilation' | t }}</h2>
            <p class="card__hint">{{ 'Review the need for each line every day. Early removal lowers infection risk.' | t }}</p>
            <div class="table-wrap">
              <table class="table table--stack">
                <thead><tr><th>{{ 'Patient' | t }}</th><th>{{ 'Unit' | t }}</th><th>{{ 'Device' | t }}</th><th>{{ 'Days' | t }}</th><th>{{ 'Need reviewed' | t }}</th><th>{{ 'Last bundle' | t }}</th><th></th></tr></thead>
                <tbody>
                  @for (row of data.lines; track row.id) {
                    <tr>
                      <td class="mono" [attr.data-label]="'Patient' | t">{{ row.patient_code }}</td>
                      <td [attr.data-label]="'Unit' | t">{{ row.unit_name }}</td>
                      <td [attr.data-label]="'Device' | t">{{ label(row.device_type) | t }}</td>
                      <td [attr.data-label]="'Days' | t">{{ daysOf(row.started_at) }}</td>
                      <td [attr.data-label]="'Need reviewed' | t">{{ row.necessity_reviewed_at ? (row.necessity_reviewed_at | nsDate:'datetime') : ('Not reviewed' | t) }}</td>
                      <td [attr.data-label]="'Last bundle' | t">{{ row.last_bundle ? (row.last_bundle | nsDate) : '—' }}</td>
                      <td>
                        @if (auth.has('prevention.write')) {
                          <button class="btn btn--ghost btn--sm" type="button" (click)="reviewLine(row)">{{ 'Review need' | t }}</button>
                        }
                      </td>
                    </tr>
                  }
                  @empty {
                    <tr><td colspan="7" class="table__empty">{{ 'No active lines or ventilators.' | t }}</td></tr>
                  }
                </tbody>
              </table>
            </div>
          </section>
        }

        @if (tab() === 'cleaning') {
          <div class="grid grid--sidebar">
            <section class="card">
              <h2>{{ 'Cleaning audits' | t }}</h2>
              <div class="table-wrap">
                <table class="table table--stack">
                  <thead><tr><th>{{ 'Date' | t }}</th><th>{{ 'Unit' | t }}</th><th>{{ 'Area' | t }}</th><th>{{ 'Passed' | t }}</th><th>{{ 'Issues' | t }}</th></tr></thead>
                  <tbody>
                    @for (row of data.cleaning; track row.id) {
                      <tr>
                        <td [attr.data-label]="'Date' | t">{{ row.audit_date | nsDate }}</td>
                        <td [attr.data-label]="'Unit' | t">{{ row.unit_name }}</td>
                        <td [attr.data-label]="'Area' | t">{{ row.area }}</td>
                        <td [attr.data-label]="'Passed' | t">{{ row.items_passed }}/{{ row.items_checked }}</td>
                        <td class="small" [attr.data-label]="'Issues' | t">{{ row.issues || '—' }}</td>
                      </tr>
                    }
                    @empty {
                      <tr><td colspan="5" class="table__empty">{{ 'No cleaning audits in this period.' | t }}</td></tr>
                    }
                  </tbody>
                </table>
              </div>
            </section>
            @if (auth.has('prevention.write')) {
              <section class="card">
                <h2>{{ 'Record a cleaning audit' | t }}</h2>
                <form class="stack" (ngSubmit)="saveCleaning()">
                  <label class="field">{{ 'NICU unit' | t }}
                    <select class="select" name="cUnit" [(ngModel)]="cleaning.nicu_id" required>
                      <option value="">{{ 'Select unit' | t }}</option>
                      @for (unit of units(); track unit.id) { <option [value]="unit.id">{{ unit.name }}</option> }
                    </select>
                  </label>
                  <label class="field">{{ 'Area' | t }}<input class="input" name="cArea" [(ngModel)]="cleaning.area" [placeholder]="'Bed space, shared equipment, hand hygiene station' | t" /></label>
                  <label class="field">{{ 'Date' | t }}<input class="input" type="date" name="cDate" [(ngModel)]="cleaning.audit_date" /></label>
                  <label class="field">{{ 'Items checked' | t }}<input class="input" type="number" min="1" name="cChecked" [(ngModel)]="cleaning.items_checked" /></label>
                  <label class="field">{{ 'Items passed' | t }}<input class="input" type="number" min="0" name="cPassed" [(ngModel)]="cleaning.items_passed" /></label>
                  <label class="field">{{ 'Issues found' | t }}<textarea class="textarea" name="cIssues" [(ngModel)]="cleaning.issues"></textarea></label>
                  <button class="btn" type="submit" [disabled]="saving()">{{ 'Save audit' | t }}</button>
                </form>
              </section>
            }
          </div>
        }

        @if (tab() === 'exposures') {
          <div class="grid grid--sidebar">
            <section class="card">
              <h2>{{ 'Exposure register' | t }}</h2>
              <div class="table-wrap">
                <table class="table table--stack">
                  <thead><tr><th>{{ 'Exposed on' | t }}</th><th>{{ 'Patient' | t }}</th><th>{{ 'Pathogen' | t }}</th><th>{{ 'Type' | t }}</th><th>{{ 'Isolation' | t }}</th><th></th></tr></thead>
                  <tbody>
                    @for (row of data.exposures; track row.id) {
                      <tr>
                        <td [attr.data-label]="'Exposed on' | t">{{ row.exposed_on | nsDate }}</td>
                        <td class="mono" [attr.data-label]="'Patient' | t">{{ row.patient_code || row.unit_name }}</td>
                        <td [attr.data-label]="'Pathogen' | t">{{ row.pathogen }}</td>
                        <td [attr.data-label]="'Type' | t">{{ label(row.exposure_type) | t }}</td>
                        <td [attr.data-label]="'Isolation' | t">
                          @if (row.isolation_started) {
                            <span class="badge badge--good">{{ label(row.isolation_type) | t }}</span>
                          } @else {
                            <span class="badge badge--alert">{{ 'Not started' | t }}</span>
                          }
                        </td>
                        <td>
                          @if (!row.isolation_started && auth.has('prevention.write')) {
                            <button class="btn btn--ghost btn--sm" type="button" (click)="startIsolation(row)">{{ 'Start isolation' | t }}</button>
                          }
                        </td>
                      </tr>
                    }
                    @empty {
                      <tr><td colspan="6" class="table__empty">{{ 'No exposures recorded in this period.' | t }}</td></tr>
                    }
                  </tbody>
                </table>
              </div>
            </section>
            @if (auth.has('prevention.write')) {
              <section class="card">
                <h2>{{ 'Record an exposure' | t }}</h2>
                <form class="stack" (ngSubmit)="saveExposure()">
                  <label class="field">{{ 'NICU unit' | t }}
                    <select class="select" name="eUnit" [(ngModel)]="exposure.nicu_id" required>
                      <option value="">{{ 'Select unit' | t }}</option>
                      @for (unit of units(); track unit.id) { <option [value]="unit.id">{{ unit.name }}</option> }
                    </select>
                  </label>
                  <label class="field">{{ 'Admission' | t }} ({{ 'optional' | t }})
                    <select class="select" name="eAdmission" [(ngModel)]="exposure.admission_id">
                      <option value="">{{ 'Unit level' | t }}</option>
                      @for (admission of admissions(); track admission.id) { <option [value]="admission.id">{{ admission.patient_code }}</option> }
                    </select>
                  </label>
                  <label class="field">{{ 'Pathogen' | t }}<input class="input" name="ePathogen" [(ngModel)]="exposure.pathogen" /></label>
                  <label class="field">{{ 'Exposure type' | t }}
                    <select class="select" name="eType" [(ngModel)]="exposure.exposure_type">
                      <option value="patient">{{ 'Patient' | t }}</option><option value="staff">{{ 'Staff' | t }}</option><option value="visitor">{{ 'Visitor' | t }}</option>
                    </select>
                  </label>
                  <label class="field">{{ 'Exposed on' | t }}<input class="input" type="date" name="eDate" [(ngModel)]="exposure.exposed_on" /></label>
                  <label class="field">{{ 'Isolation type' | t }}
                    <select class="select" name="eIsolation" [(ngModel)]="exposure.isolation_type">
                      <option value="contact">{{ 'Contact' | t }}</option><option value="droplet">{{ 'Droplet' | t }}</option><option value="airborne">{{ 'Airborne' | t }}</option>
                    </select>
                  </label>
                  <label class="field field--inline">
                    <input type="checkbox" name="eStarted" [(ngModel)]="exposure.isolation_started" />
                    {{ 'Isolation started' | t }}
                  </label>
                  <label class="field">{{ 'Notes' | t }}<textarea class="textarea" name="eNotes" [(ngModel)]="exposure.notes"></textarea></label>
                  <button class="btn" type="submit" [disabled]="saving()">{{ 'Save exposure' | t }}</button>
                </form>
              </section>
            }
          </div>
        }

        @if (tab() === 'antimicrobials') {
          <div class="grid grid--sidebar">
            <section class="card">
              <h2>{{ 'Antimicrobial courses' | t }}</h2>
              <div class="table-wrap">
                <table class="table table--stack">
                  <thead><tr><th>{{ 'Patient' | t }}</th><th>{{ 'Drug' | t }}</th><th>{{ 'Started' | t }}</th><th>{{ 'Ended' | t }}</th><th>{{ 'Indication' | t }}</th></tr></thead>
                  <tbody>
                    @for (row of data.antimicrobials; track row.id) {
                      <tr>
                        <td class="mono" [attr.data-label]="'Patient' | t">{{ row.patient_code }}</td>
                        <td [attr.data-label]="'Drug' | t">{{ row.drug_name }}</td>
                        <td [attr.data-label]="'Started' | t">{{ row.started_on | nsDate }}</td>
                        <td [attr.data-label]="'Ended' | t">{{ row.ended_on ? (row.ended_on | nsDate) : ('Ongoing' | t) }}</td>
                        <td class="small" [attr.data-label]="'Indication' | t">{{ row.indication || '—' }}</td>
                      </tr>
                    }
                    @empty {
                      <tr><td colspan="5" class="table__empty">{{ 'No antimicrobial courses in this period.' | t }}</td></tr>
                    }
                  </tbody>
                </table>
              </div>
            </section>
            @if (auth.has('prevention.write')) {
              <section class="card">
                <h2>{{ 'Record a course' | t }}</h2>
                <form class="stack" (ngSubmit)="saveAntimicrobial()">
                  <label class="field">{{ 'Admission' | t }}
                    <select class="select" name="aAdmission" [(ngModel)]="antimicrobial.admission_id" required>
                      <option value="">{{ 'Select admission' | t }}</option>
                      @for (admission of admissions(); track admission.id) { <option [value]="admission.id">{{ admission.patient_code }}</option> }
                    </select>
                  </label>
                  <label class="field">{{ 'Drug' | t }}<input class="input" name="aDrug" [(ngModel)]="antimicrobial.drug_name" /></label>
                  <label class="field">{{ 'Started' | t }}<input class="input" type="date" name="aStart" [(ngModel)]="antimicrobial.started_on" /></label>
                  <label class="field">{{ 'Ended' | t }}<input class="input" type="date" name="aEnd" [(ngModel)]="antimicrobial.ended_on" /></label>
                  <label class="field">{{ 'Indication' | t }}<input class="input" name="aIndication" [(ngModel)]="antimicrobial.indication" /></label>
                  <button class="btn" type="submit" [disabled]="saving()">{{ 'Save course' | t }}</button>
                </form>
              </section>
            }
          </div>
        }

        <div class="note" style="margin-top:16px">
          @for (line of data.methodology; track line) {
            <p class="small muted" style="margin:0 0 4px">{{ line }}</p>
          }
        </div>
      } @else {
        <p class="empty-state">{{ 'Loading prevention data…' | t }}</p>
      }
    </div>
  `,
  styles: [
    `
      .kpis {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 12px;
        margin-top: 16px;
      }
      .stack {
        display: flex;
        flex-direction: column;
        gap: 10px;
        margin-top: 12px;
      }
      .checklist {
        display: grid;
        gap: 6px;
      }
      .checklist__item {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 12.5px;
      }
      .field--inline {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-direction: row;
      }
    `,
  ],
})
export class PreventionComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  private i18n = inject(I18nService);
  readonly auth = inject(AuthService);

  readonly summary = signal<PreventionSummary | null>(null);
  readonly units = signal<Unit[]>([]);
  readonly admissions = signal<AdmissionOption[]>([]);
  readonly saving = signal(false);
  readonly tab = signal<Tab>('hand_hygiene');

  readonly checklistItems = ['hand_hygiene', 'skin_antisepsis', 'barrier_precautions', 'dressing_intact', 'hub_scrub', 'tubing_change'];
  checklist: Record<string, boolean> = {};

  hh = { nicu_id: '', audit_date: today(), shift: 'day', staff_role: 'nurse', moments_observed: null as number | null, moments_compliant: null as number | null, notes: '' };
  bundle = { admission_id: '', bundle_type: 'central_line_maintenance', checked_on: today(), notes: '' };
  cleaning = { nicu_id: '', area: '', audit_date: today(), items_checked: null as number | null, items_passed: null as number | null, issues: '' };
  exposure = { nicu_id: '', admission_id: '', pathogen: '', exposure_type: 'patient', exposed_on: today(), isolation_started: false, isolation_type: 'contact', notes: '' };
  antimicrobial = { admission_id: '', drug_name: '', started_on: today(), ended_on: '', indication: '' };

  readonly label = title;
  readonly badge = badgeClass;
  readonly pct = (part: number, total: number): number => (total > 0 ? Math.round((part / total) * 100) : 0);

  complianceTone(value: number | null): 'teal' | 'warn' | 'critical' {
    if (value === null) {
      return 'warn';
    }
    return value >= 90 ? 'teal' : value >= 80 ? 'warn' : 'critical';
  }

  periodText(): string {
    const range = this.summary()?.range;
    return range ? this.i18n.fill('Period {from} → {to}', { from: range.from, to: range.to }) : '';
  }

  observedText(count: number): string {
    return this.i18n.fill('{n} moments observed', { n: count });
  }

  checksText(count: number): string {
    return this.i18n.fill('{n} checks', { n: count });
  }

  lineDaysText(days: number): string {
    return this.i18n.fill('{n} line-days', { n: days });
  }

  bandLabel(band: string): string {
    const labels: Record<string, string> = {
      under_1000g: 'Under 1000 g',
      '1000_1500g': '1000-1500 g',
      over_1500g: 'Over 1500 g',
      unknown: 'Unknown',
    };
    return labels[band] ?? band;
  }

  daysOf(startedAt: string): number {
    return Math.max(0, Math.floor((Date.now() - new Date(startedAt.replace(' ', 'T')).getTime()) / 86400000));
  }

  bands(units: any[]): { key: string; unit: string; band: string; events: number; line_days: number; rate: number | null }[] {
    const rows: { key: string; unit: string; band: string; events: number; line_days: number; rate: number | null }[] = [];
    for (const unit of units) {
      for (const band of unit.clabsi_by_birth_weight ?? []) {
        if (band.events === 0 && band.line_days === 0) {
          continue;
        }
        rows.push({ key: unit.unit_code + band.band, unit: unit.unit, band: band.band, events: band.events, line_days: band.line_days, rate: band.rate_per_1000_line_days });
      }
    }
    return rows;
  }

  toggleItem(item: string, checked: boolean): void {
    this.checklist = { ...this.checklist, [item]: checked };
  }

  ngOnInit(): void {
    this.refresh();
    this.api.get<{ data: Unit[] }>('/meta/units').subscribe({ next: (r) => this.units.set(r.data), error: () => undefined });
    this.api.get<{ data: AdmissionOption[] }>('/meta/admissions', { search: '' }).subscribe({ next: (r) => this.admissions.set(r.data), error: () => undefined });
  }

  saveHandHygiene(): void {
    if (!this.hh.nicu_id) {
      this.toast.error(this.i18n.t('Select a NICU unit.'));
      return;
    }
    this.post('/prevention/hand-hygiene', { ...this.hh, nicu_id: Number(this.hh.nicu_id) }, 'Hand hygiene audit saved.', () => {
      this.hh = { ...this.hh, moments_observed: null, moments_compliant: null, notes: '' };
    });
  }

  saveBundle(): void {
    if (!this.bundle.admission_id) {
      this.toast.error(this.i18n.t('Select an admission.'));
      return;
    }
    const items: Record<string, boolean> = {};
    for (const item of this.checklistItems) {
      items[item] = this.checklist[item] === true;
    }
    this.post('/prevention/bundles', { ...this.bundle, admission_id: Number(this.bundle.admission_id), items }, 'Care bundle check saved.', () => {
      this.checklist = {};
    });
  }

  saveCleaning(): void {
    if (!this.cleaning.nicu_id) {
      this.toast.error(this.i18n.t('Select a NICU unit.'));
      return;
    }
    this.post('/prevention/cleaning', { ...this.cleaning, nicu_id: Number(this.cleaning.nicu_id) }, 'Cleaning audit saved.', () => {
      this.cleaning = { ...this.cleaning, area: '', items_checked: null, items_passed: null, issues: '' };
    });
  }

  saveExposure(): void {
    if (!this.exposure.nicu_id) {
      this.toast.error(this.i18n.t('Select a NICU unit.'));
      return;
    }
    this.post(
      '/prevention/exposures',
      {
        ...this.exposure,
        nicu_id: Number(this.exposure.nicu_id),
        admission_id: this.exposure.admission_id ? Number(this.exposure.admission_id) : null,
      },
      'Exposure recorded.',
      () => {
        this.exposure = { ...this.exposure, pathogen: '', notes: '', isolation_started: false };
      },
    );
  }

  saveAntimicrobial(): void {
    if (!this.antimicrobial.admission_id) {
      this.toast.error(this.i18n.t('Select an admission.'));
      return;
    }
    this.post(
      '/prevention/antimicrobials',
      { ...this.antimicrobial, admission_id: Number(this.antimicrobial.admission_id) },
      'Antimicrobial course saved.',
      () => {
        this.antimicrobial = { ...this.antimicrobial, drug_name: '', ended_on: '', indication: '' };
      },
    );
  }

  startIsolation(row: { id: number }): void {
    this.saving.set(true);
    this.api.put(`/prevention/exposures/${row.id}/isolation`, { isolation_started: true, isolation_type: 'contact' }).subscribe({
      next: () => {
        this.saving.set(false);
        this.toast.success(this.i18n.t('Isolation status updated.'));
        this.refresh();
      },
      error: (error: unknown) => this.fail(error),
    });
  }

  reviewLine(row: { id: number }): void {
    this.saving.set(true);
    this.api.post(`/prevention/lines/${row.id}/review`, {}).subscribe({
      next: () => {
        this.saving.set(false);
        this.toast.success(this.i18n.t('Line need reviewed.'));
        this.refresh();
      },
      error: (error: unknown) => this.fail(error),
    });
  }

  private post(path: string, body: Record<string, unknown>, message: string, reset: () => void): void {
    this.saving.set(true);
    this.api.post(path, body).subscribe({
      next: () => {
        this.saving.set(false);
        this.toast.success(this.i18n.t(message));
        reset();
        this.refresh();
      },
      error: (error: unknown) => this.fail(error),
    });
  }

  private refresh(): void {
    this.api.get<PreventionSummary>('/prevention/summary').subscribe({
      next: (response) => this.summary.set(response),
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  private fail(error: unknown): void {
    this.saving.set(false);
    this.toast.error(this.api.errorMessage(error));
  }
}
