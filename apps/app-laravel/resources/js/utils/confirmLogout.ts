import Swal from 'sweetalert2';

/** Asks before signing out. Resolves true only when the user confirms. */
export async function confirmLogout(): Promise<boolean> {
  const result = await Swal.fire({
    icon: 'question',
    title: 'ออกจากระบบ',
    text: 'ต้องการออกจากระบบใช่หรือไม่',
    showCancelButton: true,
    confirmButtonText: 'ออกจากระบบ',
    cancelButtonText: 'ยกเลิก',
    confirmButtonColor: '#1a3673',
    cancelButtonColor: '#64748b',
    reverseButtons: true,
    focusCancel: true,
  });

  return result.isConfirmed;
}
