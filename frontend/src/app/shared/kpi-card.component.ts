import { Component, input } from '@angular/core';

@Component({
  selector: 'app-kpi-card',
  standalone: true,
  template: `
    <article class="kpi" [class]="'kpi kpi--' + tone()">
      <p class="kpi__label">{{ label() }}</p>
      <p class="kpi__value">{{ value() }}</p>
      @if (hint()) {
        <p class="kpi__hint">{{ hint() }}</p>
      }
    </article>
  `,
  styles: [
    `
      .kpi {
        background: #fff;
        border: 1px solid var(--line);
        border-radius: 14px;
        padding: 16px 18px;
        display: flex;
        flex-direction: column;
        gap: 6px;
        box-shadow: var(--shadow-sm);
        border-top: 3px solid var(--teal);
      }
      .kpi--critical {
        border-top-color: var(--danger);
      }
      .kpi--warn {
        border-top-color: var(--amber);
      }
      .kpi--navy {
        border-top-color: var(--navy);
      }
      .kpi__label {
        font-size: 12px;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        color: var(--muted);
        margin: 0;
        font-weight: 600;
      }
      .kpi__value {
        font-size: 30px;
        line-height: 1.1;
        font-weight: 700;
        color: var(--navy);
        margin: 0;
      }
      .kpi__hint {
        font-size: 12px;
        color: var(--muted);
        margin: 0;
      }
    `,
  ],
})
export class KpiCardComponent {
  readonly label = input.required<string>();
  readonly value = input.required<string | number>();
  readonly hint = input<string>('');
  readonly tone = input<'teal' | 'critical' | 'warn' | 'navy'>('teal');
}
