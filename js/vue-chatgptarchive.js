const app = Vue.createApp({
	template: `<Transition name="initial" appear>
					<div>
						<h1 class="text-3xl font-bold mb-4">Import ChatGPT Conversations</h1>

						<!-- Upload -->
						<fieldset class="border-2 border-stone-200 p-6 my-8 rounded-md">
						  <legend class="text-lg font-semibold">ChatGPT Archive Upload</legend>
						  <p class="mb-4">Upload the <strong>.zip</strong> file containing your ChatGPT conversations.</p>

						  <div class="mb-6">
						    <label class="block mb-2 font-semibold">ZIP Upload</label>
						    <input 
						      type="file" 
						      accept=".zip" 
						      @change="onFileChange" 
						      class="border border-stone-300 rounded px-4 py-2 w-full focus:outline-none focus:ring-2 focus:ring-indigo-500"
						    >
						  </div>

						  <p class="mt-4 mb-2 font-semibold">How to download the archive from ChatGPT:</p>
						  <ul class="list-disc list-inside text-stone-700 space-y-1">
						    <li>Click on your account profile at the bottom left.</li>
						    <li>Choose <em>Settings</em> from the menu.</li>
						    <li>Open the <em>Data Control</em> tab.</li>
						    <li>Click the button to export your data archive.</li>
						  </ul>
						</fieldset>

						<!-- Conversations List -->
						<fieldset v-if="conversations.length" class="border-2 border-stone-200 p-4 my-8">
							<legend class="text-lg font-medium">Available Chats</legend>
							<p>
								Choose individual conversations you want to convert into content pages — or simply select all. You can later review, edit, and optimize the generated pages within Typemill. Each chat can be stored only once. If you want to store all chats again, you can reset the entire chat list.
							</p>

							<div class="flex items-center justify-between my-4">
								<div class="flex space-x-4">
									<button @click="selectAllConversations"
										class="px-3 py-2 bg-white border border-stone-300 hover:bg-stone-100 rounded">
										Select All
									</button>
									<button @click="deselectAllConversations"
										class="px-3 py-2 bg-white border border-stone-300 hover:bg-stone-100 rounded">
										Deselect All
									</button>
								</div>

								<!-- Reset button, styled with red border and warning hover -->
								<button 
									@click = "resetAllConversations"
									class = "px-3 py-2 border border-stone-300 bg-red-100 text-red-600 rounded hover:bg-rose-500 hover:text-white disabled:opacity-50"
									>
									Reset Chat List
								</button>
							</div>

							<ul class="space-y-2">
								<li v-for="conv in pagedConversations" :key="conv.id" class="flex items-center">
									<input 
										type="checkbox" 
										v-model="conv.used" 
										:disabled="conv.stored" 
										class="mr-2"
									>
									<span>{{ conv.title }}</span>
									<span 
										v-if="conv.stored" 
										class="ml-3 px-2 py-1 text-xs text-teal-500 bg-stone-100 border border-stone-200 rounded-full" border border-teal
									>
										Page created
									</span>
								</li>
							</ul>
							<div v-if="totalPages > 1">
								<ul class="w-full flex flex-wrap py-3 text-xs">
									<li v-for="num in totalPages" :key="num" class="py-1">
										<button 
											@click.prevent="goToPage(num)" 
											:class="[
												'py-2 px-1 mr-1 w-7 transition duration-100 hover:bg-stone-900 hover:text-white',
												Number(num) === Number(currentPage) 
													? 'bg-stone-900 text-white' 
													: 'bg-white text-black'
											]"
										>{{ num }}</button>
									</li>
								</ul>
							</div>	
						</fieldset>

						<!-- Storing Options -->
						<fieldset v-if="conversations.length" class="flex flex-wrap justify-between border-2 border-stone-200 p-4 my-8">
							<legend class="text-lg font-medium">Store Chats</legend>
							<p>
								You can store chats either in the <strong>root</strong> folder or in a separate folder named <strong>“chatgptarchive”</strong>. 
								Since Typemill supports a maximum of around 100 pages per folder, the system will automatically create subfolders to keep the archive organized. 
								Choose <strong>Root</strong> if you are using Typemill solely as a ChatGPT archive and do not have other content. 
								Select <strong>chatgptarchive</strong> if you want to keep your archive separate from other content.
							</p>

							<div class="mb-4 mt-4">
								<label class="block font-semibold mb-2">Storage Location</label>
								<div class="space-y-1">
									<label class="flex items-center">
										<input type="radio" value="root" v-model="storageFolder" class="mr-2">
										<span><strong>Root</strong>: Store chats directly in the root folder, organized into subfolders.</span>
									</label>
									<label class="flex items-center">
										<input type="radio" value="chatgptarchive" v-model="storageFolder" class="mr-2">
										<span><strong>chatgptarchive</strong>: Store chats in a dedicated “chatgptarchive” folder to keep them separate.</span>
									</label>
								</div>
							</div>

							<p>
								You can also choose to sort your chats and subfolders either in <strong>chronological</strong> order or by <strong>thematic</strong> topics.
							</p>

							<div class="mb-4 mt-4">
								<label class="block font-semibold mb-2">Storage Mode</label>
								<div class="space-y-1">
									<label class="flex items-center">
										<input type="radio" value="date" v-model="storageMode" class="mr-2">
										<span><strong>Chronological</strong>: Group chats by their creation date (default).</span>
									</label>
									<label class="flex items-center">
										<input type="radio" value="keyword" v-model="storageMode" class="mr-2">
										<span><strong>Thematic</strong>: Group chats by keyword topics extracted from their titles.</span>
									</label>
								</div>
							</div>

							<!-- Explanations or keyword list -->
							<div v-if="storageMode === 'date'" class="text-sm text-stone-500 mb-4">
								<p>Chats will be stored chronologically in folders with names like <code>01-20240302</code>, each containing up to 70 files.</p>
							</div>

							<div v-if="storageMode === 'keyword'" class="mb-4 w-full">
								<p class="text-sm text-stone-500 mb-2">
									Chats will be grouped into folders by topic. Keywords are auto-detected from conversation titles. You can edit, add, or remove them as needed.
								</p>

								<div v-if="keywordSuggestions.length">
									<div class="flex mb-4 justify-between">
										<p class="font-semibold mt-6 mb-2">Keyword Suggestions</p>
										<button 
											@click="extractKeywordSuggestions"
											class="mt-4 px-3 py-2 bg-white border border-stone-300 hover:bg-stone-100 rounded"
										>
											🔄 Regenerate Suggestions
										</button>
									</div>
									<ul class="space-y-2 mb-4">
										<li v-for="(word, index) in keywordSuggestions" :key="index" class="flex items-start space-x-2">
											<span class="w-6 text-right text-stone-500 py-1">{{ index + 1 }}.</span>
											<input
												type="text"
												v-model="keywordSuggestions[index]"
												@input="sanitizeKeywordInput(index)"
												class="w-full px-2 py-1 border border-stone-300 rounded"
											>

											<!-- Up/Down move buttons -->
											<div class="flex">
												<button 
													@click="moveKeywordUp(index)" 
													:disabled="index === 0"
													class="px-2 py-1 text-stone-500 hover:text-stone-800 hover:bg-stone-200 transition-100"
												>↑
												</button>
												<button 
													@click="moveKeywordDown(index)" 
													:disabled="index === keywordSuggestions.length - 1"
													class="px-2 py-1 text-stone-500 hover:text-stone-800 hover:bg-stone-200 transition-100"
												>↓
												</button>
											</div>

											<button 
												@click="removeKeyword(index)"
												:disabled="keywordSuggestions.length <= minKeywordCount"
												class="px-2 py-1 text-sm bg-red-100 text-red-600 rounded hover:bg-red-200 disabled:opacity-50 mt-1"
											>
												Remove
											</button>
										</li>
									</ul>
								</div>

								<div class="flex space-x-2 mb-2">
									<input
										type="text"
										v-model="newKeyword"
										@input="sanitizeKeywordInput()"
										@keydown.enter.prevent="addKeyword"
										placeholder="New keyword"
										class="flex-1 px-2 py-1 border border-stone-300 rounded"
									>
									<button 
										@click="addKeyword"
										:disabled="keywordSuggestions.length >= 50"
										class="px-3 py-1 text-sm bg-stone-700 text-white rounded hover:bg-stone-900 disabled:opacity-50"
									>
										Add
									</button>
								</div>

								<p v-if="newKeywordError" class="text-sm text-red-500 mb-4">{{ newKeywordError }}</p>

								<p class="text-sm text-stone-500">
									Min: {{ minKeywordCount }} keywords, Max: 50. Only A–Z, 0–9, spaces, and underscores are allowed. Max 50 characters per keyword.
								</p>
							</div>

							<div>
								<button @click="storeChats" class="w-full px-4 py-2 bg-stone-600 text-white hover:bg-stone-800">
									Store/sync selected chats to folder ChatGPT-Archive
								</button>
							</div>

							<!-- Chat Storage Overlay -->
							<div v-if="isStoring" class="fixed inset-0 flex items-center justify-center bg-black bg-opacity-80 z-50 px-4">
								<div class="bg-stone-900 text-white rounded-lg shadow-lg max-w-6xl w-full flex flex-col md:flex-row p-6 gap-6 overflow-hidden h-full">

									<!-- Icon & Loader -->
									<div class="flex flex-col items-center justify-center w-full md:w-1/3 m-auto">

										<p class="mt-4 text-stone-300 text-lg font-semibold text-center">
											Storing Chats, please wait ... <br/>
											{{storeProcessed}} / {{storeTotal}}
										</p>

										<!-- Cancel Button -->
										<button @click="isCancelled = true" class="mt-4 text-sm text-rose-500 hover:border-rose-500">
											Cancel
										</button>
									</div>

									<!-- Log Output -->
										<div
											ref="logContainer"
											class="w-full h-full md:w-2/3 bg-stone-800 p-4 rounded overflow-y-auto text-sm font-mono"
										>
										<p class="text-stone-300 font-semibold mb-2">Log:</p>
										<ul class="space-y-1">
											<li v-for="(log, index) in storeLog" :key="index">{{ log }}</li>
										</ul>
									</div>

								</div>
							</div>

						</fieldset>

						<div v-else-if="conversationsFetched">
							<p>No conversations found.</p>
						</div>
					</div>
				</Transition>`,
	data() {
		return {
//			folderName: 'ChatGPT-Archive',
			conversations: [],
			convLength: 0,
			conversationsFetched: false,
			totalPages: 0,
			perPage: 50,
			currentPage: 1,
			storageMode: 'date',
			storageFolder: 'root',
			keywordSuggestions: [],
			keywordValid: {},
			newKeyword: '',
			newKeywordError: '',
			keywordsLoaded: false,	

			isStoring: false,
			isCancelled: false,
			progress: 0,
			storeLog: [],
			storeTotal: 0,
			storeProcessed: 0,
		};
	},
	mounted(){
		this.fetchConversations();
		this.getKeywords();
	},
	watch: {
		storageMode(newMode) {
			if (newMode === 'keyword') {
				if (this.keywordSuggestions.length === 0) {
					this.extractKeywordSuggestions();
				}
			}
		},
		keywordSuggestions: {
			handler(newList) {
				if (this.keywordsLoaded) {
					this.saveKeywordSuggestions(newList);
				}
			},
			deep: true,
		},
	},
	computed: {
		pagedConversations() {
			const start = (this.currentPage - 1) * this.perPage;
			const end = start + this.perPage;
			return this.conversations.slice(start, end);
		},
		minKeywordCount() {
			return Math.ceil(this.conversations.length / 50);
		}
	},
	methods: {
		extractKeywordSuggestions() {
			const stopwords = new Set([
				'and','the','for','with','from','this','that','you','your','how','can','all',
				'are','was','were','use','using','into','what','when','where','why','who','which',
				'will','get','have','make','like','about','been','more','some','very','out','just',
				'than','then','such','each','also','may','any','via','one','not','their','there',
				'should','would','could'
			]);

			const wordCounts = {};

			this.conversations.forEach(conv => {
				const words = (conv.title || '').split(/\W+/);

				words.forEach(word => {
					if (!word || word.length < 3) return;

					const lower = word.toLowerCase();

					// Skip words that are all lowercase (likely unimportant)
					if (word === lower) return;

					// Skip common stopwords
					if (stopwords.has(lower)) return;

					// Count with original casing preserved
					wordCounts[word] = (wordCounts[word] || 0) + 1;
				});
			});

			const sorted = Object.entries(wordCounts)
				.filter(([, count]) => count >= 2) // skip rare
				.sort((a, b) => b[1] - a[1])
				.map(([word, count]) => ({ word, count }));

			this.keywordSuggestions = sorted.slice(0, 20).map(({ word }) => word);
		},
		sanitizeKeywordInput(index = null) {
			const pattern = /[^a-zA-Z0-9 _]/g;

			if (index !== null) {
				let raw = this.keywordSuggestions[index];
				let clean = raw.replace(pattern, '').slice(0, 50);
				this.keywordSuggestions[index] = clean;
			} else {
				let raw = this.newKeyword;
				let clean = raw.replace(pattern, '').slice(0, 50);
				this.newKeyword = clean;
			}
		},
		addKeyword() {
			const trimmed = this.newKeyword.trim();

			if (!trimmed) return;
			if (this.keywordSuggestions.includes(trimmed)) return;
			if (this.keywordSuggestions.length >= 50) return;

			this.keywordSuggestions.push(trimmed);
			this.newKeyword = '';
		},
		removeKeyword(index) {
			if (this.keywordSuggestions.length <= this.minKeywordCount) return;

			this.keywordSuggestions.splice(index, 1);
			delete this.keywordValid[index];
		},
		getKeywords() {
			tmaxios.get('/api/v2/getkeywords')
				.then(response => {
					const loaded = response.data.keywords || [];
					this.keywordSuggestions = loaded;
					this.keywordsLoaded = true;				
				})
				.catch(error => {
					this.keywordSuggestions = [];
					this.keywordsLoaded = true;
					console.warn('Could not load keywords', error);
				});
		},
		saveKeywordSuggestions(keywords) {
			tmaxios.post('/api/v2/savekeywords', {
				keywords: keywords
			})
			.then(() => {
				// Optional: success feedback
				console.log('Keywords saved.');
			})
			.catch(err => {
				console.error('Failed to save keywords', err);
			});
		},
		moveKeywordUp(index) {
			if (index > 0) {
				const temp = this.keywordSuggestions[index];
				this.keywordSuggestions.splice(index, 1);
				this.keywordSuggestions.splice(index - 1, 0, temp);
			}
		},
		moveKeywordDown(index) {
			if (index < this.keywordSuggestions.length - 1) {
				const temp = this.keywordSuggestions[index];
				this.keywordSuggestions.splice(index, 1);
				this.keywordSuggestions.splice(index + 1, 0, temp);
			}
		},
		createPagination() {
			this.convLength = this.conversations.length;
			this.totalPages = Math.ceil(this.convLength / this.perPage);
			this.currentPage = 1;
		},
		goToPage(num) {
			if (num >= 1 && num <= this.totalPages) {
				this.currentPage = num;
			}
		},
		selectAllConversations() {
			this.conversations.forEach(conv => {
				if (conv.used !== true) {
					conv.used = true;
				}
			});
		},
		deselectAllConversations() {
			this.conversations.forEach(conv => {
				if (!conv.stored) {
					conv.used = false;
				}
			});
		},
		resetAllConversations() {

			this.conversations.forEach(conv => {
				conv.used = false;
				conv.stored = false;
			});

			this.saveConversationIndex()
		},
		onFileChange(e) {
			if (e.target.files.length === 0) return;

			const file = e.target.files[0];
			const size = file.size / 1024 / 1024;

			if (file.type.match('zip.*'))
			{
				if (size > this.maxfilesize)
				{
					this.error = 'The maximal size of files is ' + this.maxfilesize + ' MB';
					return;
				}

				let reader = new FileReader();
				reader.readAsDataURL(file);
				reader.onload = (event) => 
				{
					tmaxios.post('/api/v2/uploadconversations',{
						'file':	event.target.result,
						'name': file.name,
					})
				    .then((response) =>
				    {
						this.fetchConversations();
				    })
				    .catch((error) =>
				    {
						if(error.response)
						{
							let message = handleErrorMessage(error);
							if(message)
							{
								this.error = message;
							}
						}
				    });
				}
			}
		},		
		fetchConversations() {
			tmaxios.get('/api/v2/getconversations')
				.then(response => {
					this.conversations = response.data.conversations || [];
					this.conversationsFetched = true;
					this.createPagination();
				})
				.catch(() => {
					this.conversationsFetched = true;
				});
		},
		saveConversationIndex() {
			tmaxios.post('/api/v2/saveconversations', {
				index: this.conversations
			})
			.then(() => {
				this.message = 'Conversation selections saved.';
			})
			.catch((error) => {
				this.error = 'Failed to save conversation index.';
			});
		},
		async storeChats() {
			this.isStoring = true;
			this.isCancelled = false;
			this.progress = 0;
			this.storeLog = [];
			this.storeProcessed = 0;
			this.storeTotal = this.conversations.length;

			for (let i = 0; i < this.storeTotal; i++) {
				if (this.isCancelled)
				{
					this.storeLog.push(`⏹️ Cancelled at conversation ${i + 1}`);
					break;
				}

				const conversation = this.conversations[i];

				if(conversation.used === true && !conversation.stored)
				{
					try {
						const response = await tmaxios.post('/api/v2/chat2page', {
							conversation,
							index: i, /* the index in the array, used to store changes in the index with php */
							mode: this.storageMode,
							keywords: this.keywordSuggestions,
							storageFolder: this.storageFolder
						});
						
						this.storeLog.push(`✅ Stored chat ${i + 1}: ${response.data.message || 'OK'}`);
						this.scrollWindow();
					} 
					catch (error)
					{
						this.storeLog.push(`❌ Error storing chat ${i + 1}: ${error.message}`);
						this.scrollWindow();
					}
				}

				this.storeProcessed++;
				this.progress = Math.round((this.storeProcessed / this.storeTotal) * 100);
			}

			this.isStoring = false;
			this.clearNavigation();
			this.fetchConversations();
		},
		cancelStoring() {
			this.isCancelled = true;
			this.clearNavigation();
		},
		scrollWindow()
		{
			this.$nextTick(() => {
				const el = this.$refs.logContainer;
				if (el) {
					el.scrollTop = el.scrollHeight;
				}
			});
		},
		clearNavigation() {
			tmaxios.delete('/api/v1/clearnavigation', {
			})
			.then(() => {
				console.info('navigation cleared');
			})
			.catch(err => {
				console.error(err);
				console.info('Failed to clear navigation.');
			});
		}
	}
})