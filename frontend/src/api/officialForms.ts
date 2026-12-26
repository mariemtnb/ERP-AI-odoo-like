import { api } from "./client";
import { download } from "./declarations";

export interface OfficialForm { key: string; name_fr: string; name_ar: string }

export const listOfficialForms = async () => (await api.get<{ results: OfficialForm[] }>("/official-forms")).data.results;
export const downloadBlankForm = (f: OfficialForm) => download(`/official-forms/${f.key}`, `${f.key}.pdf`);
export const downloadOfficialWithholding = (paymentId: number, number: string) =>
  download(`/payments/${paymentId}/certificate/official`, `${number || "certificat"}-officiel.pdf`);
export const downloadOfficialSalary = (year: number, employeeId: number) =>
  download(`/employer-declaration/${year}/certificates/${employeeId}/official`, `certificat-salaires-${year}-officiel.pdf`);
export const downloadOfficialEmployer = (year: number) =>
  download(`/employer-declaration/${year}/official`, `declaration-employeur-${year}-officielle.pdf`);
