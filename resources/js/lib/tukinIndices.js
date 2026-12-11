export function submitTukinIndices(form) {
    // React Inertia's transform() returns void, not a chainable form.
    form.transform((data) => ({
        ...data,
        indices: data.indices.filter((row) => row.percentage !== ''),
    }));
    form.put('/payroll/tukin-indices', { preserveScroll: true });
}
