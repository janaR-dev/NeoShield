export interface UserProfile {
  id: number;
  full_name: string;
  email: string;
  role_code: string;
  role_name: string;
  facility_id: number | null;
  facility_name: string | null;
  nicu_id: number | null;
  nicu_name: string | null;
}

export interface Session {
  token: string;
  user: UserProfile;
  permissions: string[];
}

export interface Unit {
  id: number;
  name: string;
  code: string;
  facility_id: number;
  facility_name: string;
}

export interface SeriesPoint {
  label: string;
  values: { name: string; value: number }[];
}

export interface DataPoint {
  label: string;
  value: number;
}

export interface Pagination {
  page: number;
  per_page: number;
  total: number;
  pages: number;
}
