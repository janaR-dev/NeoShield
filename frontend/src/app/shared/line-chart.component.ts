import { Component, computed, input } from '@angular/core';
import { SeriesPoint } from '../core/models';

const COLORS = ['#0e9f8e', '#1d4ed8', '#f59e0b', '#dc2626', '#7c3aed'];

interface Line {
  name: string;
  color: string;
  path: string;
}

@Component({
  selector: 'app-line-chart',
  standalone: true,
  template: `
    <div class="chart">
      @if (series().length === 0) {
        <p class="chart__empty">No data for this period.</p>
      } @else {
        <svg [attr.viewBox]="'0 0 720 ' + height()" preserveAspectRatio="none" role="img" [attr.aria-label]="caption()">
          @for (tick of yTicks(); track tick.y) {
            <line x1="48" [attr.y1]="tick.y" x2="708" [attr.y2]="tick.y" stroke="#e6ecf3" stroke-width="1" />
            <text x="42" [attr.y]="tick.y + 4" text-anchor="end" class="axis">{{ tick.label }}</text>
          }
          @for (line of lines(); track line.name) {
            <path [attr.d]="line.path" fill="none" [attr.stroke]="line.color" stroke-width="2.2" stroke-linejoin="round" />
          }
          @for (label of xLabels(); track label.x) {
            <text [attr.x]="label.x" [attr.y]="height() - 6" text-anchor="middle" class="axis">{{ label.text }}</text>
          }
        </svg>
        <div class="legend">
          @for (line of lines(); track line.name) {
            <span class="legend__item"><span class="legend__dot" [style.background]="line.color"></span>{{ line.name }}</span>
          }
        </div>
      }
    </div>
  `,
  styles: [
    `
      .chart {
        width: 100%;
      }
      svg {
        width: 100%;
        height: 240px;
        display: block;
      }
      .axis {
        font-size: 10px;
        fill: var(--muted);
      }
      .legend {
        display: flex;
        gap: 16px;
        flex-wrap: wrap;
        margin-top: 8px;
        font-size: 12px;
        color: var(--muted);
      }
      .legend__item {
        display: inline-flex;
        align-items: center;
        gap: 6px;
      }
      .legend__dot {
        width: 9px;
        height: 9px;
        border-radius: 50%;
        display: inline-block;
      }
      .chart__empty {
        color: var(--muted);
        font-size: 13px;
        margin: 24px 0;
      }
    `,
  ],
})
export class LineChartComponent {
  readonly series = input<SeriesPoint[]>([]);
  readonly caption = input<string>('Trend chart');
  readonly height = input<number>(240);

  readonly lines = computed<Line[]>(() => {
    const data = this.series();
    if (data.length === 0) {
      return [];
    }
    const names = data[0].values.map((point) => point.name);
    const max = this.maximum();
    const width = 660;
    const top = 16;
    const usable = this.height() - 48;
    return names.map((name, index) => {
      const points = data
        .map((point, pointIndex) => {
          const value = point.values.find((entry) => entry.name === name)?.value ?? 0;
          const x = 48 + (data.length === 1 ? width / 2 : (pointIndex / (data.length - 1)) * width);
          const y = top + usable - (value / max) * usable;
          return `${x.toFixed(1)},${y.toFixed(1)}`;
        })
        .join(' ');
      return { name, color: COLORS[index % COLORS.length], path: `M ${points.replace(/ /g, ' L ')}` };
    });
  });

  readonly yTicks = computed(() => {
    const max = this.maximum();
    return [0, 0.25, 0.5, 0.75, 1].map((fraction) => ({
      y: 16 + (this.height() - 48) * (1 - fraction),
      label: Math.round(max * fraction).toString(),
    }));
  });

  readonly xLabels = computed(() => {
    const data = this.series();
    if (data.length === 0) {
      return [];
    }
    const indexes = data.length <= 3 ? data.map((_, index) => index) : [0, Math.floor((data.length - 1) / 2), data.length - 1];
    return indexes.map((index) => ({
      x: 48 + (data.length === 1 ? 330 : (index / (data.length - 1)) * 660),
      text: data[index].label.slice(5),
    }));
  });

  private maximum(): number {
    const values = this.series().flatMap((point) => point.values.map((entry) => entry.value));
    return Math.max(1, ...values) * 1.15;
  }
}
