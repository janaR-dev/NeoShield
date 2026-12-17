import { Component, computed, input } from '@angular/core';
import { DataPoint } from '../core/models';

@Component({
  selector: 'app-bar-chart',
  standalone: true,
  template: `
    <div class="bars">
      @if (rows().length === 0) {
        <p class="empty">No data for this period.</p>
      }
      @for (row of rows(); track row.label) {
        <div class="bar">
          <span class="bar__label" [title]="row.label">{{ row.label }}</span>
          <span class="bar__track"><span class="bar__fill" [style.width.%]="row.width"></span></span>
          <span class="bar__value">{{ row.value }}</span>
        </div>
      }
    </div>
  `,
  styles: [
    `
      .bars {
        display: flex;
        flex-direction: column;
        gap: 9px;
      }
      .bar {
        display: grid;
        grid-template-columns: minmax(90px, 34%) 1fr 42px;
        align-items: center;
        gap: 10px;
        font-size: 12px;
      }
      .bar__label {
        color: var(--text);
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
      }
      .bar__track {
        background: #eef3f8;
        height: 12px;
        border-radius: 99px;
        overflow: hidden;
      }
      .bar__fill {
        display: block;
        height: 100%;
        background: linear-gradient(90deg, var(--teal), #38bdf8);
        border-radius: 99px;
        min-width: 2px;
      }
      .bar__value {
        text-align: right;
        font-weight: 600;
        color: var(--navy);
      }
      .empty {
        color: var(--muted);
        font-size: 13px;
        margin: 16px 0;
      }
    `,
  ],
})
export class BarChartComponent {
  readonly data = input<DataPoint[]>([]);

  readonly rows = computed(() => {
    const data = [...this.data()].sort((a, b) => b.value - a.value).slice(0, 10);
    const max = Math.max(1, ...data.map((point) => point.value));
    return data.map((point) => ({ ...point, width: (point.value / max) * 100 }));
  });
}
