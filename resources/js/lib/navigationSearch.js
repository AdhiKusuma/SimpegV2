export function navigationSearchContext(url, filters = {}, title = '') {
    const [path, query = ''] = String(url || '/').split('?');
    const contextual = Object.prototype.hasOwnProperty.call(filters, 'search');
    const target = contextual ? path : '/pegawai';
    const params = contextual ? Object.fromEntries(new URLSearchParams(query)) : {};
    if (contextual) Object.assign(params, filters);
    delete params.page;
    delete params.search;

    const supportsPosition = ['/pegawai', '/jabatan', '/mutasi'].includes(target);
    return {
        target,
        params,
        contextual,
        label: contextual ? title || 'halaman ini' : 'Data Pegawai',
        placeholder: supportsPosition ? 'Cari nama, ID pegawai, atau jabatan' : `Cari di ${title || 'halaman ini'}`,
    };
}
