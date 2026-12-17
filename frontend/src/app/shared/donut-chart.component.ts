import { Component, computed, input } from '@angular/core';
import { DataPoint } from '../core/models';

const COLORS = ['#0e9f8e', '#1d4ed8', '#f59e0b', '#dc2626', '#7c3aed', '#0891b2', '#64748b'];

@Component({
  selector: 'app-donut-chart',
  standalone: true,
  template: `
    <div class="donut">
      @if (total() === 0) {
        <p class="empty">No data for this period.</p>
      } @else {
        <svg viewBox="0 0 120 120" role="img" [attr.aria-label]="caption()">
          @for (slice of slices(); track slice.label) {
            <circle cx="60" cy="60" r="44" fill="none" [attr.stroke]="slice.color" stroke-width="18"
              [attr.stroke-dasharray]="slice.dash" [attr.stroke-dashoffset]="slice.offset"
              transform="rotate(-90 60 60)" />
          }
          <text x="60" y="58" text-anchor="middle" class="total">{{ total() }}</text>
          <text x="60" y="74" text-anchor="middle" class="sub">records</text>
        </svg>
        <ul class="legend">
          @for (slice of slices(); track slice.label) {
            <li><span class="dot" [style.background]="slice.color"></span>{{ slice.label }} <strong>{{ slice.value }}</strong></li>
          }
        </ul>
      }
    </div>
  `,
  styles: [
    `
      .donut {
        display: flex;
        align-items: center;
        gap: 18px;
        flex-wrap: wrap;
      }
      svg {
        width: 140px;
        height: 140px;
        flex: 0 0 auto;
      }
      .total {
        font-size: 20px;
        font-weight: 700;
        fill: var(--navy);
      }
      .sub {
        font-size: 8px;
        fill: var(--muted);
      }
      .legend {
        list-style: none;
        margin: 0;
        padding: 0;
        display: flex;
        flex-direction: column;
        gap: 6px;
        font-size: 12px;
        color: var(--muted);
      }
      .legend strong {
        color: var(--navy);
        margin-left: 4px;
      }
      .dot {
        display: inline-block;
        width: 9px;
        height: 9px;
        border-radius: 50%;
        margin-right: 7px;
      }
      .empty {
        color: var(--muted);
        font-size: 13px;
      }
    `,
  ],
})
export class DonutChartComponent {
  readonly data = input<DataPoint[]>([]);
  readonly caption = input<string>('Distribution');

  readonly total = computed(() => this.data().reduce((sum, point) => sum + point.value, 0));

  readonly slices = computed(() => {
    const data = this.data();
    const total = this.total() || 1;
    const circumference = 2 * Math.PI * 44;
    let offset = 0;
    return data.map((point, index) => {
      const portion = point.value / total;
      const dash = `${portion * circumference} ${circumference}`;
      const slice = { label: point.label, value: point.value, color: COLORS[index % COLORS.length], dash, offset: -offset };
      offset += portion * circumference;
      return slice;
    });
  });
}
