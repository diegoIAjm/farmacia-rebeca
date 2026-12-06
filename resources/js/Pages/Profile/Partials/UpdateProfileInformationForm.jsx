import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import { useForm, usePage } from '@inertiajs/react';

export default function UpdateProfileInformation({ className = '' }) {
    const user = usePage().props.auth.user;

    const { data, setData, patch, errors, processing } = useForm({
        nombre: user.nombre ?? '',
        email: user.email ?? '',
    });

    const submit = (e) => {
        e.preventDefault();

        patch(route('profile.update'), { preserveScroll: true });
    };

    return (
        <section className={className}>
            <header>
                <h2 className="text-lg font-medium text-gray-900">Mis datos</h2>
                <p className="mt-1 text-sm text-gray-600">
                    Usuario <strong>{user.username}</strong> · {user.rol_etiqueta}{user.sucursal_nombre ? ` · ${user.sucursal_nombre}` : ''}
                </p>
            </header>

            <form onSubmit={submit} className="mt-6 space-y-6">
                <div>
                    <InputLabel htmlFor="nombre" value="Nombre completo" />
                    <TextInput id="nombre" className="mt-1 block w-full" value={data.nombre} onChange={(e) => setData('nombre', e.target.value)} required isFocused autoComplete="name" />
                    <InputError className="mt-2" message={errors.nombre} />
                </div>

                <div>
                    <InputLabel htmlFor="email" value="Email (opcional)" />
                    <TextInput id="email" type="email" className="mt-1 block w-full" value={data.email} onChange={(e) => setData('email', e.target.value)} autoComplete="email" />
                    <InputError className="mt-2" message={errors.email} />
                </div>

                <PrimaryButton disabled={processing}>Guardar</PrimaryButton>
            </form>
        </section>
    );
}
