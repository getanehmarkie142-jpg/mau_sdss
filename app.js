async function sendApiRequest(action, payload = {}) {
  try {
    const response = await fetch('process.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({ action, ...payload }),
    });

    const data = await response.json();

    if (!response.ok || data.success === false) {
      throw new Error(data.message || 'Request failed.');
    }

    return data;
  } catch (error) {
    console.error('API request error:', error);
    throw error;
  }
}

async function createUser() {
  try {
    const payload = {
      full_name: 'Amanuel Tesfaye',
      username: 'student2',
      email: 'student2@mau.edu.et',
    };

    const result = await sendApiRequest('create', payload);
    console.log('Created user:', result.data);
  } catch (error) {
    alert(error.message);
  }
}

async function fetchUser(id) {
  try {
    const result = await sendApiRequest('get', { id });
    console.log('User details:', result.data);
  } catch (error) {
    alert(error.message);
  }
}

async function fetchUserList() {
  try {
    const result = await sendApiRequest('list');
    console.log('User list:', result.data);
  } catch (error) {
    alert(error.message);
  }
}

// Example usage
(async () => {
  await fetchUserList();
  await createUser();
  await fetchUser(1);
})();
