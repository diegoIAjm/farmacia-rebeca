// Importes llegan como cadenas decimales; se evitan conversiones binarias.
const unidades = (valor) => {
    const texto = String(valor ?? '0');
    const negativo = texto.startsWith('-');
    const [entero, fraccion = ''] = (negativo ? texto.slice(1) : texto).split('.');
    if (!/^\d+$/.test(entero) || !/^\d{0,4}$/.test(fraccion)) throw new Error('Importe decimal inválido');
    const valorEntero = BigInt(entero) * 10000n + BigInt(fraccion.padEnd(4, '0'));
    return negativo ? -valorEntero : valorEntero;
};
const textoUnidades = (valor) => {
    const signo = valor < 0n ? '-' : '';
    const digitos = (valor < 0n ? -valor : valor).toString().padStart(5, '0');
    return `${signo}${digitos.slice(0, -4)}.${digitos.slice(-4)}`;
};
export const sumarDecimales = (valores) => textoUnidades(valores.reduce((total, valor) => total + unidades(valor), 0n));
export const restarDecimales = (a, b) => textoUnidades(unidades(a) - unidades(b));
export const promedioCentavos = (valor, cantidad) => {
    if (!cantidad) return '0.00';
    const total = unidades(valor);
    const signo = total < 0n ? -1n : 1n;
    const divisor = BigInt(cantidad) * 100n;
    const centavos = signo * (((total < 0n ? -total : total) + divisor / 2n) / divisor);
    return textoUnidades(centavos * 100n);
};
export const monedaExacta = (valor) => {
    const texto = textoUnidades(unidades(valor));
    const [entero, fraccion] = texto.split('.');
    const decimales = fraccion.slice(0, 2) + fraccion.slice(2).replace(/0+$/, '');
    return `Bs ${entero}.${decimales}`;
};
